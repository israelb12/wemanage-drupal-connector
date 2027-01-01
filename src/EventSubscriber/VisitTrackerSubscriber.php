<?php

namespace Drupal\wemanage_connector\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Lightweight, privacy-friendly visitor analytics (runs on KernelEvents::TERMINATE).
 */
class VisitTrackerSubscriber implements EventSubscriberInterface {

  /**
   * The config factory.
   */
  protected ConfigFactoryInterface $configFactory;
  /**
   * The database connection.
   */
  protected Connection $database;
  /**
   * The current user.
   */
  protected AccountProxyInterface $currentUser;
  /**
   * The admin route context.
   */
  protected AdminContext $adminContext;

  public function __construct(
    ConfigFactoryInterface $config_factory,
    Connection $database,
    AccountProxyInterface $current_user,
    AdminContext $admin_context,
  ) {
    $this->configFactory = $config_factory;
    $this->database = $database;
    $this->currentUser = $current_user;
    $this->adminContext = $admin_context;
  }

  /**
   * Registers the kernel terminate listener.
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::TERMINATE => ['onTerminate', 0],
    ];
  }

  /**
   * Records a privacy-friendly page view after the response is sent.
   */
  public function onTerminate(TerminateEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    $config = $this->configFactory->get('wemanage_connector.settings');
    if (!$config->get('enable_analytics')) {
      return;
    }

    $request = $event->getRequest();
    $response = $event->getResponse();
    if ($request->getMethod() !== 'GET' || $response->getStatusCode() !== 200) {
      return;
    }

    // Only track HTML pages; skip admin, API, JSON:API, assets, bots.
    $contentType = (string) $response->headers->get('Content-Type', '');
    if ($contentType !== '' && stripos($contentType, 'text/html') === FALSE) {
      return;
    }

    $path = (string) $request->getPathInfo();
    if (
      $this->adminContext->isAdminRoute() ||
      preg_match('#^/(admin|api|jsonapi|user/login|core|sites/default/files|batch|contextual|quickedit|toolbar|robots\.txt|favicon\.ico)#i', $path)
    ) {
      return;
    }

    $ua = (string) $request->headers->get('User-Agent', '');
    if ($ua !== '' && preg_match('/bot|crawl|spider|slurp|mediapartners|facebookexternalhit|lighthouse|headless/i', $ua)) {
      return;
    }

    // Determine device category.
    $device = 'desktop';
    if (preg_match('/ipad|tablet|playbook|silk/i', $ua)) {
      $device = 'tablet';
    }
    elseif (preg_match('/mobile|iphone|ipod|android.*mobile|windows phone/i', $ua)) {
      $device = 'mobile';
    }

    // Privacy-friendly daily salted hash (no raw IP stored).
    $salt = gmdate('Y-m-d') . '|' . (string) $config->get('api_key');
    $visitorHash = hash('sha256', $salt . '|' . (string) $request->getClientIp() . '|' . $ua);

    $refHost = '';
    $ref = (string) $request->headers->get('Referer', '');
    if ($ref !== '') {
      $parsed = parse_url($ref, PHP_URL_HOST);
      if (is_string($parsed) && strcasecmp($parsed, (string) $request->getHost()) !== 0) {
        $refHost = mb_substr(strtolower($parsed), 0, 191);
      }
    }

    $title = '';
    $html = (string) $response->getContent();
    if ($html !== '' && preg_match('/<title[^>]*>([^<]{1,250})<\/title>/i', $html, $m)) {
      $title = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    try {
      $this->database->insert('wemanage_visits')
        ->fields([
          'path' => mb_substr($path ?: '/', 0, 255),
          'title' => mb_substr($title, 0, 255),
          'visitor_hash' => $visitorHash,
          'referrer_host' => $refHost,
          'utm_source' => mb_substr((string) $request->query->get('utm_source', ''), 0, 128),
          'utm_medium' => mb_substr((string) $request->query->get('utm_medium', ''), 0, 128),
          'utm_campaign' => mb_substr((string) $request->query->get('utm_campaign', ''), 0, 128),
          'device' => $device,
          'created' => time(),
        ])
        ->execute();
    }
    catch (\Throwable $e) {
      // Never break page rendering on analytics insert failure.
    }
  }

}
