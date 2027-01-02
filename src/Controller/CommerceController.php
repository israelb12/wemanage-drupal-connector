<?php

namespace Drupal\wemanage_connector\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Read-only Drupal Commerce data for WEmanage. */
class CommerceController extends ControllerBase {

  /**
   * Returns Drupal Commerce orders, products and sales statistics.
   */
  public function commerce(Request $request): JsonResponse {
    $error = \Drupal::service('wemanage_connector.auth')->verify($request);
    if ($error) {
      return $error;
    }
    try {
      $mh = \Drupal::moduleHandler();
      $detected = [];
      if ($mh->moduleExists('commerce_order')) {
        $detected[] = [
          'key' => 'drupal_commerce',
          'label' => 'Drupal Commerce',
          'ready' => \Drupal::entityTypeManager()->hasDefinition('commerce_order'),
        ];
      }
      $action = (string) $request->query->get('action', 'detect');
      if ($action === 'detect') {
        return new JsonResponse(['ok' => TRUE, 'connector_version' => '1.2.2', 'extensions' => $detected]);
      }
      if (!$detected) {
        return new JsonResponse(['ok' => FALSE, 'error' => 'Drupal Commerce is not enabled.', 'extensions' => []], 404);
      }
      $requested = (string) $request->query->get('extension', '');
      if ($requested !== '' && $requested !== 'drupal_commerce') {
        return new JsonResponse(['ok' => FALSE, 'error' => 'The requested e-commerce extension is not enabled.'], 404);
      }
      $base = ['ok' => TRUE, 'extension' => 'drupal_commerce', 'extensions' => $detected];
      $etm = \Drupal::entityTypeManager();
      $orders = $etm->getStorage('commerce_order');
      $page = max(1, (int) $request->query->get('page', 1));
      $limit = max(1, min(100, (int) $request->query->get('limit', 25)));
      $search = trim((string) $request->query->get('search', ''));
      $filter = (string) $request->query->get('filter', '');

      if ($action === 'order') {
        $id = (int) $request->query->get('order_id', 0);
        $order = $id ? $orders->load($id) : NULL;
        if ($order && (int) $order->get('placed')->value === 0) {
          $order = NULL;
        }
        return new JsonResponse($base + ['order' => $order ? $this->orderData($order, TRUE) : NULL]);
      }

      if ($action === 'stats') {
        $from = (int) $request->query->get('from', 0);
        $to = (int) $request->query->get('to', time());
        $q = $orders->getQuery()->accessCheck(FALSE)
          ->condition('placed', $from, '>=')->condition('placed', $to, '<')
          ->condition('state', ['draft', 'canceled', 'cancelled'], 'NOT IN')
          ->sort('placed', 'ASC')->range(0, 5001);
        $ids = array_values($q->execute());
        $truncated = count($ids) > 5000;
        $series = [];
        foreach (array_chunk(array_slice($ids, 0, 5000), 100) as $chunk) {
          foreach ($orders->loadMultiple($chunk) as $order) {
            $price = $order->getTotalPrice();
            $currency = $price ? $price->getCurrencyCode() : '';
            $day = gmdate('Y-m-d', (int) $order->get('placed')->value);
            $key = $day . '|' . $currency;
            if (!isset($series[$key])) {
              $series[$key] = ['date' => $day, 'currency' => $currency, 'orders' => 0, 'sales' => 0.0];
            }
            $series[$key]['orders']++;
            $series[$key]['sales'] = round($series[$key]['sales'] + ($price ? (float) $price->getNumber() : 0), 2);
          }
          $etm->getStorage('commerce_order')->resetCache($chunk);
        }
        ksort($series);
        return new JsonResponse($base + ['series' => array_values($series), 'truncated' => $truncated]);
      }

      if ($action === 'orders') {
        $q = $orders->getQuery()->accessCheck(FALSE)->exists('placed')->condition('placed', 0, '>');
        if ($filter !== '') {
          $q->condition('state', $filter);
        }
        if ($search !== '') {
          $or = $q->orConditionGroup()
            ->condition('order_number', $search, 'CONTAINS')
            ->condition('mail', $search, 'CONTAINS');
          if (ctype_digit($search)) {
            $or->condition('order_id', (int) $search);
          }
          $q->condition($or);
        }
        $ids = array_values($q->sort('placed', 'DESC')->range(($page - 1) * $limit, $limit + 1)->execute());
        $more = count($ids) > $limit;
        $items = [];
        $loaded = $orders->loadMultiple(array_slice($ids, 0, $limit));
        foreach (array_slice($ids, 0, $limit) as $id) {
          if (isset($loaded[$id])) {
            $items[] = $this->orderData($loaded[$id], FALSE);
          }
        }
        return new JsonResponse(
          $base + ['items' => $items, 'page' => $page, 'has_next' => $more, 'truncated' => FALSE],
        );
      }

      if ($action === 'products') {
        if (!$mh->moduleExists('commerce_product')) {
          return new JsonResponse($base + ['items' => [], 'page' => $page, 'has_next' => FALSE, 'truncated' => FALSE]);
        }
        $storage = $etm->getStorage('commerce_product');
        $q = $storage->getQuery()->accessCheck(FALSE);
        if ($search !== '') {
          $or = $q->orConditionGroup()->condition('title', $search, 'CONTAINS')->condition('variations.entity.sku', $search, 'CONTAINS');
          $q->condition($or);
        }
        if ($filter === 'active') {
          $q->condition('status', 1);
        }
        // Drupal Commerce core does not define a universal inventory field.
        $items = [];
        $more = FALSE;
        $truncated = FALSE;
        if (in_array($filter, ['low_stock', 'out_of_stock'], TRUE)) {
          $scanned = 0;
          $matched = 0;

          while (TRUE) {
            $batchQuery = clone $q;
            $ids = array_values($batchQuery->sort('product_id', 'DESC')->range($scanned, 100)->execute());
            if (!$ids) {
              break;
            }
            $loaded = $storage->loadMultiple($ids);
            foreach ($ids as $id) {
              $scanned++;
              $item = $this->productData($loaded[$id]);
              $qty = $item['quantity'];
              if ($qty === NULL) {
                continue;
              }
              if ($filter === 'low_stock' && ($qty <= 0 || $qty > 5)) {
                continue;
              }
              if ($filter === 'out_of_stock' && $qty > 0) {
                continue;
              }
              if ($matched++ < ($page - 1) * $limit) {
                continue;
              }
              if (count($items) >= $limit) {
                $more = TRUE;
                break 2;
              }
              $items[] = $item;
            }
            if (count($ids) < 100) {
              break;
            }
            if ($scanned >= 3000) {
              $truncated = TRUE;
              break;
            }
          }
        }
        else {
          $ids = array_values($q->sort('product_id', 'DESC')->range(($page - 1) * $limit, $limit + 1)->execute());
          $more = count($ids) > $limit;
          $loaded = $storage->loadMultiple(array_slice($ids, 0, $limit));
          foreach (array_slice($ids, 0, $limit) as $id) {
            if (isset($loaded[$id])) {
              $items[] = $this->productData($loaded[$id]);
            }
          }
        }
        return new JsonResponse(
          $base + ['items' => $items, 'page' => $page, 'has_next' => $more, 'truncated' => $truncated],
        );
      }
      return new JsonResponse(['ok' => FALSE, 'error' => 'Unknown commerce action'], 400);
    }
    catch (\Throwable $e) {
      \Drupal::logger('wemanage_connector')->error('Commerce read failed: @message', ['@message' => $e->getMessage()]);
      return new JsonResponse(['ok' => FALSE, 'error' => 'Could not read e-commerce data from Drupal Commerce.'], 500);
    }
  }

  /**
   * Converts a Commerce order into the JSON structure returned by the API.
   */
  private function orderData($order, bool $detail): array {
    $price = $order->getTotalPrice();
    $items = [];
    $count = 0;
    foreach ($order->getItems() as $item) {
      $qty = (float) $item->getQuantity();
      $count += $qty;
      if ($detail) {
        $unit = $item->getUnitPrice();
        $total = $item->getTotalPrice();
        $purchased = $item->getPurchasedEntity();
        $items[] = [
          'name' => (string) $item->getTitle(),
          'sku' => $purchased && method_exists($purchased, 'getSku') ? (string) $purchased->getSku() : '',
          'quantity' => $qty,
          'price' => $unit ? (float) $unit->getNumber() : 0,
          'total' => $total ? (float) $total->getNumber() : 0,
        ];
      }
    }
    $customer = $order->getCustomer();
    $name = '';
    $phone = '';
    $billing = $order->getBillingProfile();
    if ($billing && $billing->hasField('address') && !$billing->get('address')->isEmpty()) {
      $address = $billing->get('address')->first();
      $name = trim((string) $address->given_name . ' ' . (string) $address->family_name);
      if ($billing->hasField('telephone')) {
        $phone = (string) $billing->get('telephone')->value;
      }
    }
    if ($name === '' && $customer && $customer->isAuthenticated()) {
      $name = (string) $customer->getDisplayName();
    }
    $state = $order->getState();
    $stateId = (string) $state->getId();
    $total = $price ? (float) $price->getNumber() : 0;
    $paid = $order->getTotalPaid();
    $out = [
      'id' => (string) $order->id(),
      'number' => (string) ($order->getOrderNumber() ?: $order->id()),
      'date' => (int) $order->get('placed')->value,
      'total' => $total,
      'currency' => $price ? (string) $price->getCurrencyCode() : '',
      'status' => $stateId,
      'status_name' => (string) $state->getLabel(),
      'customer_name' => $name,
      'email' => (string) $order->getEmail(),
      'telephone' => $phone,
      'items_count' => $count,
      'payment_method' => '',
      'shipping_method' => '',
      'excluded' => in_array($stateId, ['draft', 'canceled', 'cancelled'], TRUE),
      'paid' => $paid && $price ? ((float) $paid->getNumber() >= $total) : NULL,
      'extension' => 'drupal_commerce',
    ];
    if ($detail) {
      $out['items'] = $items;
    }
    return $out;
  }

  /**
   * Converts a Commerce product into the JSON structure returned by the API.
   */
  private function productData($product): array {
    $variation = $product->getDefaultVariation();
    $price = $variation ? $variation->getPrice() : NULL;
    $qty = NULL;
    if ($variation) {
      foreach (['commerce_stock', 'commerce_stock_level', 'stock', 'field_stock'] as $field) {
        if ($variation->hasField($field) && !$variation->get($field)->isEmpty() && is_numeric($variation->get($field)->value)) {
          $qty = (int) $variation->get($field)->value;
          break;
        }
      }
    }
    return [
      'id' => (string) $product->id(),
      'name' => (string) $product->getTitle(),
      'sku' => $variation ? (string) $variation->getSku() : '',
      'quantity' => $qty,
      'price' => $price ? (float) $price->getNumber() : NULL,
      'currency' => $price ? (string) $price->getCurrencyCode() : '',
      'status' => (bool) $product->isPublished(),
      'image' => '',
      'extension' => 'drupal_commerce',
    ];
  }

}
