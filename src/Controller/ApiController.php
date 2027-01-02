<?php

namespace Drupal\wemanage_connector\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Authenticated JSON API controller for WEmanage Connector (Drupal 10 & 11).
 */
class ApiController extends ControllerBase {

  /**
   * Authenticates request via WmAuthService.
   */
  protected function auth(Request $request): ?JsonResponse {
    /** @var \Drupal\wemanage_connector\Service\WmAuthService $svc */
    $svc = \Drupal::service('wemanage_connector.auth');
    return $svc->verify($request);
  }

  /**
   * Decodes JSON request body safely.
   */
  protected function jsonBody(Request $request): array {
    $raw = (string) $request->getContent();
    if ($raw === '') {
      return [];
    }
    $decoded = json_decode($raw, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * GET /api/wemanage/v1/ping.
   */
  public function ping(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }

    // Optionally save connection_key sent by WEmanage during connect handshake.
    $connKey = trim((string) $request->query->get('connection_key', ''));
    if ($connKey !== '') {
      \Drupal::configFactory()->getEditable('wemanage_connector.settings')
        ->set('connection_key', $connKey)
        ->save();
    }

    $siteConfig = $this->config('system.site');
    $mh = \Drupal::moduleHandler();

    return new JsonResponse([
      'ok' => TRUE,
      'platform' => 'drupal',
      'module_version' => '1.2.1',
      'site_name' => (string) ($siteConfig->get('name') ?: 'Drupal Site'),
      'site_slogan' => (string) ($siteConfig->get('slogan') ?: ''),
      'site_mail' => (string) ($siteConfig->get('mail') ?: ''),
      'site_url' => $request->getSchemeAndHttpHost(),
      'https' => $request->isSecure(),
      'drupal_version' => \Drupal::VERSION,
      'php_version' => PHP_VERSION,
      'timezone' => (string) ($this->config('system.date')->get('timezone.default') ?: date_default_timezone_get()),
      'language' => \Drupal::languageManager()->getDefaultLanguage()->getId(),
      'capabilities' => [
        'webform' => $mh->moduleExists('webform'),
        'contact' => $mh->moduleExists('contact'),
        'jsonapi' => $mh->moduleExists('jsonapi'),
        'media' => $mh->moduleExists('media'),
        'taxonomy' => $mh->moduleExists('taxonomy'),
        'menu_link_content' => $mh->moduleExists('menu_link_content'),
        'dblog' => $mh->moduleExists('dblog'),
        'update' => $mh->moduleExists('update'),
        'commerce' => $mh->moduleExists('commerce_order'),
      ],
    ]);
  }

  /**
   * GET /api/wemanage/v1/stats/overview?period=today|yesterday|week|month|year.
   */
  public function statsOverview(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }

    $period = (string) $request->query->get('period', 'week');
    $now = time();
    $startOfToday = strtotime('today');
    switch ($period) {
      case 'today':
        $from = $startOfToday;
        $to = $now;
        break;

      case 'yesterday':
        $from = $startOfToday - 86400;
        $to = $startOfToday - 1;
        break;

      case 'month':
        $from = $now - (30 * 86400);
        $to = $now;
        break;

      case 'year':
        $from = $now - (365 * 86400);
        $to = $now;
        break;

      case 'week':
      default:
        $period = 'week';
        $from = $now - (7 * 86400);
        $to = $now;
        break;
    }

    $db = \Drupal::database();
    $views = 0;
    $visitors = 0;
    $topPages = [];
    $referrers = [];
    $utms = [];
    $devices = ['desktop' => 0, 'mobile' => 0, 'tablet' => 0];
    $daily = [];

    if ($db->schema()->tableExists('wemanage_visits')) {
      $views = (int) $db->select('wemanage_visits', 'v')
        ->condition('created', [$from, $to], 'BETWEEN')
        ->countQuery()
        ->execute()
        ->fetchField();

      $visitors = (int) $db->query(
        'SELECT COUNT(DISTINCT visitor_hash) FROM {wemanage_visits} WHERE created BETWEEN :from AND :to',
        [':from' => $from, ':to' => $to]
      )->fetchField();

      $rows = $db->query(
        'SELECT path, MAX(title) AS title, COUNT(*) AS views, COUNT(DISTINCT visitor_hash) AS visitors FROM {wemanage_visits} WHERE created BETWEEN :from AND :to GROUP BY path ORDER BY views DESC LIMIT 10',
        [':from' => $from, ':to' => $to]
      )->fetchAll();
      foreach ($rows as $r) {
        $topPages[] = [
          'path' => (string) $r->path,
          'title' => (string) ($r->title ?: $r->path),
          'views' => (int) $r->views,
          'visitors' => (int) $r->visitors,
        ];
      }

      $refRows = $db->query(
        "SELECT referrer_host, COUNT(*) AS views FROM {wemanage_visits} WHERE created BETWEEN :from AND :to AND referrer_host <> '' GROUP BY referrer_host ORDER BY views DESC LIMIT 10",
        [':from' => $from, ':to' => $to]
      )->fetchAll();
      foreach ($refRows as $r) {
        $referrers[] = ['host' => (string) $r->referrer_host, 'views' => (int) $r->views];
      }

      $utmRows = $db->query(
        "SELECT utm_source, utm_medium, utm_campaign, COUNT(*) AS views FROM {wemanage_visits} WHERE created BETWEEN :from AND :to AND utm_source <> '' GROUP BY utm_source, utm_medium, utm_campaign ORDER BY views DESC LIMIT 10",
        [':from' => $from, ':to' => $to]
      )->fetchAll();
      foreach ($utmRows as $r) {
        $utms[] = [
          'source' => (string) $r->utm_source,
          'medium' => (string) $r->utm_medium,
          'campaign' => (string) $r->utm_campaign,
          'views' => (int) $r->views,
        ];
      }

      $devRows = $db->query(
        'SELECT device, COUNT(*) AS views FROM {wemanage_visits} WHERE created BETWEEN :from AND :to GROUP BY device',
        [':from' => $from, ':to' => $to]
      )->fetchAll();
      foreach ($devRows as $r) {
        $dKey = (string) $r->device;
        if (isset($devices[$dKey])) {
          $devices[$dKey] = (int) $r->views;
        }
      }

      // Daily series (portable across MySQL/MariaDB/SQLite by grouping in PHP).
      $tsRows = $db->query(
        'SELECT created, visitor_hash FROM {wemanage_visits} WHERE created BETWEEN :from AND :to ORDER BY created ASC LIMIT 5000',
        [':from' => $from, ':to' => $to]
      )->fetchAll();
      $byDay = [];
      foreach ($tsRows as $r) {
        $day = gmdate('Y-m-d', (int) $r->created);
        if (!isset($byDay[$day])) {
          $byDay[$day] = ['views' => 0, 'hashes' => []];
        }
        $byDay[$day]['views']++;
        $byDay[$day]['hashes'][(string) $r->visitor_hash] = TRUE;
      }
      foreach ($byDay as $day => $info) {
        $daily[] = ['date' => $day, 'views' => $info['views'], 'visitors' => count($info['hashes'])];
      }
    }

    // Content & user & leads counts.
    $publishedNodes = (int) \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('status', 1)->count()->execute();
    $draftNodes = (int) \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('status', 0)->count()->execute();
    $activeUsers = (int) \Drupal::entityQuery('user')->accessCheck(FALSE)->condition('status', 1)->condition('uid', 0, '>')->count()->execute();

    $leadsPeriod = 0;
    if (\Drupal::moduleHandler()->moduleExists('webform')) {
      try {
        $leadsPeriod += (int) \Drupal::entityQuery('webform_submission')
          ->accessCheck(FALSE)
          ->condition('created', [$from, $to], 'BETWEEN')
          ->count()
          ->execute();
      }
      catch (\Throwable $e) {
      }
    }
    if ($db->schema()->tableExists('wemanage_contact_leads')) {
      $leadsPeriod += (int) $db->select('wemanage_contact_leads', 'c')
        ->condition('created', [$from, $to], 'BETWEEN')
        ->countQuery()
        ->execute()
        ->fetchField();
    }

    return new JsonResponse([
      'ok' => TRUE,
      'period' => $period,
      'analytics_enabled' => (bool) $this->config('wemanage_connector.settings')->get('enable_analytics'),
      'totals' => [
        'page_views' => $views,
        'unique_visitors' => $visitors,
        'leads' => $leadsPeriod,
        'published_content' => $publishedNodes,
        'draft_content' => $draftNodes,
        'active_users' => $activeUsers,
      ],
      'top_pages' => $topPages,
      'referrers' => $referrers,
      'utm' => $utms,
      'devices' => $devices,
      'daily' => $daily,
    ]);
  }

  /**
   * GET /api/wemanage/v1/content-types.
   */
  public function contentTypes(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $types = [];
    foreach (NodeType::loadMultiple() as $type) {
      $types[] = [
        'id' => $type->id(),
        'label' => $type->label(),
        'description' => (string) $type->getDescription(),
      ];
    }
    return new JsonResponse(['ok' => TRUE, 'types' => $types]);
  }

  /**
   * GET /api/wemanage/v1/taxonomy.
   */
  public function taxonomy(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    if (!\Drupal::moduleHandler()->moduleExists('taxonomy')) {
      return new JsonResponse(['ok' => TRUE, 'vocabularies' => []]);
    }
    $vocabs = [];
    $vStorage = \Drupal::entityTypeManager()->getStorage('taxonomy_vocabulary');
    $tStorage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
    foreach ($vStorage->loadMultiple() as $v) {
      $tids = \Drupal::entityQuery('taxonomy_term')
        ->accessCheck(FALSE)
        ->condition('vid', $v->id())
        ->range(0, 100)
        ->execute();
      $terms = [];
      foreach ($tStorage->loadMultiple($tids) as $t) {
        $terms[] = ['tid' => (int) $t->id(), 'name' => $t->label()];
      }
      $vocabs[] = [
        'vid' => $v->id(),
        'label' => $v->label(),
        'terms' => $terms,
      ];
    }
    return new JsonResponse(['ok' => TRUE, 'vocabularies' => $vocabs]);
  }

  /**
   * GET /api/wemanage/v1/content.
   */
  public function contentList(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $type = trim((string) $request->query->get('type', ''));
    $status = (string) $request->query->get('status', '');
    $search = trim((string) $request->query->get('q', ''));
    $page = max(1, (int) $request->query->get('page', 1));
    $limit = min(50, max(1, (int) $request->query->get('limit', 20)));
    $offset = ($page - 1) * $limit;

    $query = \Drupal::entityQuery('node')->accessCheck(FALSE);
    $countQuery = \Drupal::entityQuery('node')->accessCheck(FALSE);

    if ($type !== '') {
      $query->condition('type', $type);
      $countQuery->condition('type', $type);
    }
    if ($status === '1' || $status === '0') {
      $query->condition('status', (int) $status);
      $countQuery->condition('status', (int) $status);
    }
    if ($search !== '') {
      $query->condition('title', $search, 'CONTAINS');
      $countQuery->condition('title', $search, 'CONTAINS');
    }

    $total = (int) $countQuery->count()->execute();
    $nids = $query->sort('changed', 'DESC')->range($offset, $limit)->execute();
    $nodes = Node::loadMultiple($nids);

    $items = [];
    foreach ($nodes as $node) {
      $items[] = $this->serializeNode($node, FALSE);
    }

    return new JsonResponse([
      'ok' => TRUE,
      'items' => $items,
      'total' => $total,
      'page' => $page,
      'limit' => $limit,
    ]);
  }

  /**
   * GET /api/wemanage/v1/content/{nid}.
   */
  public function contentGet(Request $request, int $nid): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $node = Node::load($nid);
    if (!$node) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'not_found', 'message' => 'Content node not found.'], 404);
    }
    return new JsonResponse(['ok' => TRUE, 'item' => $this->serializeNode($node, TRUE)]);
  }

  /**
   * POST /api/wemanage/v1/content.
   */
  public function contentCreate(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $d = $this->jsonBody($request);
    $title = trim((string) ($d['title'] ?? ''));
    if ($title === '') {
      return new JsonResponse(['ok' => FALSE, 'error' => 'validation', 'message' => 'Title is required.'], 422);
    }

    $bundle = trim((string) ($d['type'] ?? 'article'));
    if (!NodeType::load($bundle)) {
      $allTypes = array_keys(NodeType::loadMultiple());
      $bundle = $allTypes[0] ?? 'page';
    }

    $values = [
      'type' => $bundle,
      'title' => $title,
      'uid' => 1,
      'status' => isset($d['status']) ? ((int) $d['status'] ? 1 : 0) : 1,
    ];

    $node = Node::create($values);
    $this->applyNodeFields($node, $d);
    $node->save();

    return new JsonResponse(['ok' => TRUE, 'item' => $this->serializeNode($node, TRUE)], 201);
  }

  /**
   * POST/PUT/PATCH /api/wemanage/v1/content/{nid}.
   */
  public function contentUpdate(Request $request, int $nid): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $node = Node::load($nid);
    if (!$node) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'not_found', 'message' => 'Content node not found.'], 404);
    }

    $d = $this->jsonBody($request);
    if (isset($d['title']) && trim((string) $d['title']) !== '') {
      $node->setTitle(trim((string) $d['title']));
    }
    if (array_key_exists('status', $d)) {
      $node->setPublished((bool) $d['status']);
    }
    $this->applyNodeFields($node, $d);
    $node->save();

    return new JsonResponse(['ok' => TRUE, 'item' => $this->serializeNode($node, TRUE)]);
  }

  /**
   * DELETE /api/wemanage/v1/content/{nid}.
   */
  public function contentDelete(Request $request, int $nid): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $node = Node::load($nid);
    if (!$node) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'not_found', 'message' => 'Content node not found.'], 404);
    }
    $node->delete();
    return new JsonResponse(['ok' => TRUE, 'deleted' => $nid]);
  }

  /**
   * Applies title, body, status and taxonomy fields from the request to a node.
   */
  protected function applyNodeFields(Node $node, array $d): void {
    if (isset($d['body']) && $node->hasField('body')) {
      $format = 'basic_html';
      if (\Drupal::entityTypeManager()->getStorage('filter_format')->load('full_html')) {
        $format = 'full_html';
      }
      elseif (!\Drupal::entityTypeManager()->getStorage('filter_format')->load('basic_html')) {
        $format = 'plain_text';
      }
      $node->set('body', [
        'value' => (string) $d['body'],
        'summary' => (string) ($d['summary'] ?? ''),
        'format' => $format,
      ]);
    }
    if (!empty($d['image_fid']) && $node->hasField('field_image')) {
      $node->set('field_image', [
        'target_id' => (int) $d['image_fid'],
        'alt' => (string) ($d['image_alt'] ?? $node->getTitle()),
      ]);
    }
    if (!empty($d['tags']) && is_array($d['tags']) && $node->hasField('field_tags') && \Drupal::moduleHandler()->moduleExists('taxonomy')) {
      $tids = [];
      $tStorage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
      foreach ($d['tags'] as $tagName) {
        $tagName = trim((string) $tagName);
        if ($tagName === '') {
          continue;
        }
        $existing = $tStorage->loadByProperties(['name' => $tagName, 'vid' => 'tags']);
        if ($existing) {
          $tids[] = ['target_id' => (int) reset($existing)->id()];
        }
        else {
          try {
            $term = $tStorage->create(['vid' => 'tags', 'name' => $tagName]);
            $term->save();
            $tids[] = ['target_id' => (int) $term->id()];
          }
          catch (\Throwable $e) {
          }
        }
      }
      if ($tids) {
        $node->set('field_tags', $tids);
      }
    }
  }

  /**
   * Converts a node into the JSON structure returned by the WEmanage API.
   */
  protected function serializeNode(Node $node, bool $full): array {
    $url = '';
    try {
      $url = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
    }
    catch (\Throwable $e) {
    }
    $bodyVal = '';
    $summary = '';
    if ($node->hasField('body') && !$node->get('body')->isEmpty()) {
      $bodyVal = (string) $node->get('body')->value;
      $summary = (string) ($node->get('body')->summary ?? '');
    }
    $imageUrl = '';
    $imageFid = NULL;
    if ($node->hasField('field_image') && !$node->get('field_image')->isEmpty()) {
      $file = $node->get('field_image')->entity;
      if ($file) {
        $imageFid = (int) $file->id();
        $imageUrl = \Drupal::service('file_url_generator')->generateAbsoluteString($file->getFileUri());
      }
    }
    $tags = [];
    if ($node->hasField('field_tags') && !$node->get('field_tags')->isEmpty()) {
      foreach ($node->get('field_tags')->referencedEntities() as $term) {
        $tags[] = $term->label();
      }
    }

    $row = [
      'nid' => (int) $node->id(),
      'type' => $node->bundle(),
      'title' => $node->getTitle(),
      'status' => $node->isPublished() ? 1 : 0,
      'author' => $node->getOwner() ? $node->getOwner()->getDisplayName() : '',
      'created' => gmdate('c', (int) $node->getCreatedTime()),
      'changed' => gmdate('c', (int) $node->getChangedTime()),
      'url' => $url,
      'image_url' => $imageUrl,
      'image_fid' => $imageFid,
      'tags' => $tags,
      'summary' => $summary ?: mb_substr(trim(strip_tags($bodyVal)), 0, 180),
    ];
    if ($full) {
      $row['body'] = $bodyVal;
    }
    return $row;
  }

  /**
   * GET /api/wemanage/v1/media.
   */
  public function mediaList(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $limit = min(50, max(1, (int) $request->query->get('limit', 24)));
    $fids = \Drupal::entityQuery('file')
      ->accessCheck(FALSE)
      ->condition('status', 1)
      ->sort('created', 'DESC')
      ->range(0, $limit)
      ->execute();

    $files = \Drupal::entityTypeManager()->getStorage('file')->loadMultiple($fids);
    $urlGen = \Drupal::service('file_url_generator');
    $items = [];
    foreach ($files as $f) {
      $items[] = [
        'fid' => (int) $f->id(),
        'id' => (string) $f->id(),
        'alt' => MediaApiController::altFor((int) $f->id()),
        'filename' => $f->getFilename(),
        'mime' => $f->getMimeType(),
        'size' => (int) $f->getSize(),
        'url' => $urlGen->generateAbsoluteString($f->getFileUri()),
        'created' => gmdate('c', (int) $f->getCreatedTime()),
      ];
    }
    return new JsonResponse(['ok' => TRUE, 'items' => $items]);
  }

  /**
   * POST /api/wemanage/v1/media/upload.
   */
  public function mediaUpload(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $d = $this->jsonBody($request);
    $b64 = (string) ($d['content_base64'] ?? '');
    $filename = preg_replace('/[^a-zA-Z0-9._-]/', '-', (string) ($d['filename'] ?? ('wemanage-' . time() . '.jpg')));
    $alt = trim((string) ($d['alt'] ?? $filename));

    if ($b64 === '') {
      return new JsonResponse(
        ['ok' => FALSE, 'error' => 'validation', 'message' => 'content_base64 is required.'],
        422,
      );
    }
    if (strpos($b64, ',') !== FALSE && strpos($b64, 'data:') === 0) {
      $b64 = substr($b64, strpos($b64, ',') + 1);
    }
    $bytes = base64_decode($b64, TRUE);
    if ($bytes === FALSE || strlen($bytes) === 0 || strlen($bytes) > 8 * 1024 * 1024) {
      return new JsonResponse(
        ['ok' => FALSE, 'error' => 'validation', 'message' => 'Invalid or oversized file (max 8MB).'],
        422,
      );
    }

    $dir = 'public://wemanage/' . gmdate('Y-m');
    /** @var \Drupal\Core\File\FileSystemInterface $fs */
    $fs = \Drupal::service('file_system');
    $fs->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

    $dest = $dir . '/' . $filename;
    $uri = class_exists(FileExists::class)
      ? $fs->saveData($bytes, $dest, FileExists::Rename)
      : $fs->saveData($bytes, $dest, FileSystemInterface::EXISTS_RENAME);

    $fileStorage = \Drupal::entityTypeManager()->getStorage('file');
    $file = $fileStorage->create([
      'uri' => $uri,
      'uid' => 1,
      'status' => 1,
    ]);
    $file->save();
    if ($alt !== '') {
      \Drupal::state()->set('wemanage_connector.media_alt.' . (int) $file->id(), $alt);
    }

    $url = \Drupal::service('file_url_generator')->generateAbsoluteString($file->getFileUri());
    return new JsonResponse([
      'ok' => TRUE,
      'item' => [
        'fid' => (int) $file->id(),
        'id' => (string) $file->id(),
        'filename' => $file->getFilename(),
        'mime' => $file->getMimeType(),
        'size' => (int) $file->getSize(),
        'url' => $url,
        'alt' => $alt,
      ],
    ], 201);
  }

  /**
   * GET /api/wemanage/v1/menus.
   */
  public function menusList(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $menus = \Drupal::entityTypeManager()->getStorage('menu')->loadMultiple();
    $out = [];
    foreach ($menus as $m) {
      $out[] = [
        'id' => $m->id(),
        'label' => $m->label(),
        'description' => (string) $m->getDescription(),
      ];
    }
    return new JsonResponse(['ok' => TRUE, 'menus' => $out]);
  }

  /**
   * GET /api/wemanage/v1/menus/{menu_name}.
   */
  public function menuItems(Request $request, string $menu_name): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $tree = \Drupal::menuTree();
    $params = $tree->getCurrentRouteMenuTreeParameters($menu_name);
    $params->setMinDepth(1)->setMaxDepth(4)->onlyEnabledLinks();
    $loaded = $tree->load($menu_name, $params);
    $manipulators = [
      ['callable' => 'menu.default_tree_manipulators:generateIndexAndSort'],
    ];
    $loaded = $tree->transform($loaded, $manipulators);

    $items = [];
    $flatten = function (array $elements, int $depth) use (&$flatten, &$items): void {
      foreach ($elements as $el) {
        $link = $el->link;
        $urlStr = '';
        try {
          $urlStr = $link->getUrlObject()->toString();
        }
        catch (\Throwable $e) {
        }
        $meta = $link->getPluginDefinition()['metadata'] ?? [];
        $items[] = [
          'plugin_id' => $link->getPluginId(),
          'entity_id' => isset($meta['entity_id']) ? (int) $meta['entity_id'] : NULL,
          'title' => (string) $link->getTitle(),
          'url' => $urlStr,
          'weight' => (int) $link->getWeight(),
          'enabled' => (bool) $link->isEnabled(),
          'depth' => $depth,
        ];
        if (!empty($el->subtree)) {
          $flatten($el->subtree, $depth + 1);
        }
      }
    };
    $flatten($loaded, 0);

    return new JsonResponse(['ok' => TRUE, 'menu' => $menu_name, 'items' => $items]);
  }

  /**
   * POST /api/wemanage/v1/menus/{menu_name}/items.
   */
  public function menuItemSave(Request $request, string $menu_name): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    if (!\Drupal::moduleHandler()->moduleExists('menu_link_content')) {
      return new JsonResponse(
        ['ok' => FALSE, 'error' => 'module_missing', 'message' => 'Custom Menu Links module is not enabled.'],
        422,
      );
    }
    $d = $this->jsonBody($request);
    $title = trim((string) ($d['title'] ?? ''));
    $uri = trim((string) ($d['uri'] ?? ''));
    if ($title === '' || $uri === '') {
      return new JsonResponse(
        ['ok' => FALSE, 'error' => 'validation', 'message' => 'title and uri are required.'],
        422,
      );
    }
    if (strpos($uri, '/') === 0) {
      $uri = 'internal:' . $uri;
    }
    $storage = \Drupal::entityTypeManager()->getStorage('menu_link_content');
    $link = $storage->create([
      'title' => $title,
      'link' => ['uri' => $uri],
      'menu_name' => $menu_name,
      'weight' => (int) ($d['weight'] ?? 0),
      'expanded' => TRUE,
    ]);
    $link->save();

    return new JsonResponse([
      'ok' => TRUE,
      'item' => [
        'entity_id' => (int) $link->id(),
        'title' => $link->getTitle(),
        'uri' => $uri,
        'menu_name' => $menu_name,
      ],
    ], 201);
  }

  /**
   * DELETE /api/wemanage/v1/menus/{menu_name}/items/{item_id}.
   */
  public function menuItemDelete(Request $request, string $menu_name, string $item_id): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    if (!\Drupal::moduleHandler()->moduleExists('menu_link_content')) {
      return new JsonResponse(
        ['ok' => FALSE, 'error' => 'module_missing', 'message' => 'Custom Menu Links module is not enabled.'],
        422,
      );
    }
    $link = \Drupal::entityTypeManager()->getStorage('menu_link_content')->load((int) $item_id);
    if (!$link) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'not_found', 'message' => 'Menu item not found.'], 404);
    }
    $link->delete();
    return new JsonResponse(['ok' => TRUE, 'deleted' => (int) $item_id]);
  }

  /**
   * GET /api/wemanage/v1/users.
   */
  public function usersList(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $limit = min(50, max(1, (int) $request->query->get('limit', 25)));
    $q = trim((string) $request->query->get('q', ''));
    $query = \Drupal::entityQuery('user')->accessCheck(FALSE)->condition('uid', 0, '>');
    if ($q !== '') {
      $or = $query->orConditionGroup()
        ->condition('name', $q, 'CONTAINS')
        ->condition('mail', $q, 'CONTAINS');
      $query->condition($or);
    }
    $uids = $query->sort('created', 'DESC')->range(0, $limit)->execute();
    $users = User::loadMultiple($uids);
    $items = [];
    foreach ($users as $u) {
      $items[] = [
        'uid' => (int) $u->id(),
        'name' => $u->getAccountName(),
        'mail' => (string) $u->getEmail(),
        'status' => $u->isActive() ? 1 : 0,
        'roles' => array_values($u->getRoles(TRUE)),
        'created' => gmdate('c', (int) $u->getCreatedTime()),
        'last_access' => $u->getLastAccessedTime() ? gmdate('c', (int) $u->getLastAccessedTime()) : NULL,
      ];
    }
    return new JsonResponse(['ok' => TRUE, 'items' => $items]);
  }

  /**
   * POST /api/wemanage/v1/users/{uid}/status.
   */
  public function userStatus(Request $request, int $uid): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    if ($uid <= 1) {
      return new JsonResponse(
        ['ok' => FALSE, 'error' => 'forbidden', 'message' => 'Cannot modify root admin user (UID 1).'],
        403,
      );
    }
    $user = User::load($uid);
    if (!$user) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'not_found', 'message' => 'User not found.'], 404);
    }
    $d = $this->jsonBody($request);
    $active = !empty($d['active']);
    $active ? $user->activate() : $user->block();
    $user->save();
    return new JsonResponse(['ok' => TRUE, 'uid' => $uid, 'status' => $user->isActive() ? 1 : 0]);
  }

  /**
   * GET /api/wemanage/v1/leads.
   */
  public function leadsList(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $limit = min(50, max(1, (int) $request->query->get('limit', 25)));
    $leads = [];

    if (\Drupal::moduleHandler()->moduleExists('webform')) {
      try {
        $sids = \Drupal::entityQuery('webform_submission')
          ->accessCheck(FALSE)
          ->sort('created', 'DESC')
          ->range(0, $limit)
          ->execute();
        $subs = \Drupal::entityTypeManager()->getStorage('webform_submission')->loadMultiple($sids);
        foreach ($subs as $sub) {
          $wf = $sub->getWebform();
          $leads[] = [
            'id' => 'webform:' . $sub->id(),
            'source' => 'webform',
            'form_id' => $wf ? 'webform:' . $wf->id() : 'webform',
            'form_name' => $wf ? (string) $wf->label() : 'Webform',
            'fields' => (array) $sub->getData(),
            'created' => gmdate('c', (int) $sub->getCreatedTime()),
          ];
        }
      }
      catch (\Throwable $e) {
      }
    }

    $db = \Drupal::database();
    if ($db->schema()->tableExists('wemanage_contact_leads')) {
      $rows = $db->select('wemanage_contact_leads', 'c')
        ->fields('c')
        ->orderBy('created', 'DESC')
        ->range(0, $limit)
        ->execute()
        ->fetchAll();
      foreach ($rows as $r) {
        $leads[] = [
          'id' => 'contact:' . $r->id,
          'source' => 'contact',
          'form_id' => 'contact:' . $r->form_id,
          'form_name' => (string) $r->form_name,
          'fields' => [
            'name' => (string) $r->name,
            'email' => (string) $r->email,
            'subject' => (string) $r->subject,
            'message' => (string) $r->message,
          ],
          'created' => gmdate('c', (int) $r->created),
        ];
      }
    }

    usort($leads, fn($a, $b) => strcmp($b['created'], $a['created']));
    return new JsonResponse(['ok' => TRUE, 'items' => array_slice($leads, 0, $limit)]);
  }

  /**
   * GET /api/wemanage/v1/health.
   */
  public function health(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }

    $cronLast = (int) \Drupal::state()->get('system.cron_last', 0);
    $db = \Drupal::database();
    $updates = [];
    $updateManagerEnabled = \Drupal::moduleHandler()->moduleExists('update');

    if ($updateManagerEnabled) {
      try {
        \Drupal::moduleHandler()->loadInclude('update', 'inc', 'update.compare');
        $available = update_get_available(FALSE);
        if (!empty($available)) {
          $projects = update_calculate_project_data($available);
          foreach ($projects as $name => $info) {
            $status = (int) ($info['status'] ?? 0);
            // 1 = NOT_SECURE, 2 = REVOKED, 3 = NOT_SUPPORTED, 4 = NOT_CURRENT
            if (in_array($status, [1, 2, 3, 4], TRUE)) {
              $updates[] = [
                'project' => $name,
                'title' => (string) ($info['title'] ?? $name),
                'current' => (string) ($info['existing_version'] ?? ''),
                'recommended' => (string) ($info['recommended'] ?? ($info['latest_version'] ?? '')),
                'security' => $status === 1,
                'status_code' => $status,
              ];
            }
          }
        }
      }
      catch (\Throwable $e) {
      }
    }

    // Status report summary via systemManager if available.
    $checks = [];
    try {
      /** @var \Drupal\system\SystemManager $sysMgr */
      $sysMgr = \Drupal::service('system.manager');
      $reqs = $sysMgr->listRequirements();
      foreach ($reqs as $key => $req) {
        $sev = (int) ($req['severity'] ?? 0);
        if ($sev >= 1) {
          $checks[] = [
            'key' => (string) $key,
            'title' => (string) ($req['title'] ?? $key),
            'value' => strip_tags((string) ($req['value'] ?? '')),
            'severity' => $sev === 2 ? 'error' : 'warning',
          ];
        }
      }
    }
    catch (\Throwable $e) {
    }

    return new JsonResponse([
      'ok' => TRUE,
      'drupal_version' => \Drupal::VERSION,
      'php_version' => PHP_VERSION,
      'memory_limit' => ini_get('memory_limit'),
      'db_driver' => $db->driver(),
      'db_version' => method_exists($db, 'version') ? $db->version() : '',
      'https' => $request->isSecure(),
      'cron_last' => $cronLast ? gmdate('c', $cronLast) : NULL,
      'cron_age_hours' => $cronLast ? round((time() - $cronLast) / 3600, 1) : NULL,
      'update_manager_enabled' => $updateManagerEnabled,
      'updates_pending' => $updates,
      'updates_count' => count($updates),
      'checks' => $checks,
    ]);
  }

  /**
   * GET /api/wemanage/v1/watchdog.
   */
  public function watchdog(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $db = \Drupal::database();
    if (!\Drupal::moduleHandler()->moduleExists('dblog') || !$db->schema()->tableExists('watchdog')) {
      return new JsonResponse(['ok' => TRUE, 'dblog_enabled' => FALSE, 'items' => []]);
    }
    $limit = min(50, max(1, (int) $request->query->get('limit', 25)));
    $rows = $db->select('watchdog', 'w')
      ->fields('w', ['wid', 'type', 'message', 'variables', 'severity', 'location', 'timestamp'])
    // Emergency..Warning.
      ->condition('severity', 4, '<=')
      ->orderBy('wid', 'DESC')
      ->range(0, $limit)
      ->execute()
      ->fetchAll();

    $sevLabels = [0 => 'emergency', 1 => 'alert', 2 => 'critical', 3 => 'error', 4 => 'warning'];
    $items = [];
    foreach ($rows as $r) {
      $msg = (string) $r->message;
      $vars = @unserialize((string) $r->variables, ['allowed_classes' => FALSE]);
      if (is_array($vars)) {
        foreach ($vars as $k => $v) {
          if (is_scalar($v)) {
            $msg = str_replace((string) $k, (string) $v, $msg);
          }
        }
      }
      $items[] = [
        'wid' => (int) $r->wid,
        'type' => (string) $r->type,
        'severity' => $sevLabels[(int) $r->severity] ?? 'warning',
        'message' => strip_tags($msg),
        'location' => (string) $r->location,
        'created' => gmdate('c', (int) $r->timestamp),
      ];
    }
    return new JsonResponse(['ok' => TRUE, 'dblog_enabled' => TRUE, 'items' => $items]);
  }

  /**
   * POST /api/wemanage/v1/cache/clear.
   */
  public function cacheClear(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    drupal_flush_all_caches();
    return new JsonResponse(['ok' => TRUE, 'cleared_at' => gmdate('c')]);
  }

  /**
   * GET /api/wemanage/v1/search?q=...
   */
  public function search(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $q = trim((string) $request->query->get('q', ''));
    if (mb_strlen($q) < 2) {
      return new JsonResponse(['ok' => TRUE, 'content' => [], 'users' => []]);
    }

    $nids = \Drupal::entityQuery('node')
      ->accessCheck(FALSE)
      ->condition('title', $q, 'CONTAINS')
      ->sort('changed', 'DESC')
      ->range(0, 6)
      ->execute();
    $content = [];
    foreach (Node::loadMultiple($nids) as $n) {
      $content[] = [
        'nid' => (int) $n->id(),
        'title' => $n->getTitle(),
        'type' => $n->bundle(),
        'status' => $n->isPublished() ? 1 : 0,
      ];
    }

    $uQuery = \Drupal::entityQuery('user')->accessCheck(FALSE)->condition('uid', 0, '>');
    $or = $uQuery->orConditionGroup()
      ->condition('name', $q, 'CONTAINS')
      ->condition('mail', $q, 'CONTAINS');
    $uids = $uQuery->condition($or)->range(0, 5)->execute();
    $users = [];
    foreach (User::loadMultiple($uids) as $u) {
      $users[] = [
        'uid' => (int) $u->id(),
        'name' => $u->getAccountName(),
        'mail' => (string) $u->getEmail(),
      ];
    }

    return new JsonResponse(['ok' => TRUE, 'content' => $content, 'users' => $users]);
  }


  public function designGet(Request $request): JsonResponse {
    if ($err = $this->auth($request)) { return $err; }
    $siteCfg = \Drupal::config('system.site');
    $themeCfg = \Drupal::config('system.theme');
    $defaultTheme = (string) ($themeCfg->get('default') ?: 'olivero');
    $tSettings = \Drupal::config($defaultTheme . '.settings');
    $globalSettings = \Drupal::config('system.theme.global');

    $logoUseDefault = $tSettings->get('logo.use_default');
    if ($logoUseDefault === NULL) { $logoUseDefault = (bool) $globalSettings->get('logo.use_default'); }
    $logoPath = (string) ($tSettings->get('logo.path') ?: $globalSettings->get('logo.path') ?: '');
    $faviconPath = (string) ($tSettings->get('favicon.path') ?: $globalSettings->get('favicon.path') ?: '');
    $primaryColor = (string) ($tSettings->get('base_primary_color') ?: '');

    $blocks = [];
    if (\Drupal::entityTypeManager()->hasDefinition('block_content')) {
      try {
        $storage = \Drupal::entityTypeManager()->getStorage('block_content');
        $ids = $storage->getQuery()->accessCheck(FALSE)->range(0, 40)->execute();
        foreach ($storage->loadMultiple($ids) as $blk) {
          $body = '';
          if ($blk->hasField('body') && !$blk->get('body')->isEmpty()) {
            $body = (string) $blk->get('body')->value;
          }
          $blocks[] = [
            'id' => (int) $blk->id(),
            'info' => (string) $blk->label(),
            'type' => (string) $blk->bundle(),
            'body' => $body,
          ];
        }
      } catch (\Throwable $e) {}
    }

    $menus = [];
    if (\Drupal::entityTypeManager()->hasDefinition('menu')) {
      try {
        $mStorage = \Drupal::entityTypeManager()->getStorage('menu');
        $lStorage = \Drupal::entityTypeManager()->hasDefinition('menu_link_content')
          ? \Drupal::entityTypeManager()->getStorage('menu_link_content') : NULL;
        foreach ($mStorage->loadMultiple() as $m) {
          $mid = (string) $m->id();
          if (in_array($mid, ['admin', 'tools', 'account'], TRUE)) { continue; }
          $items = [];
          if ($lStorage) {
            $lids = $lStorage->getQuery()->accessCheck(FALSE)->condition('menu_name', $mid)->sort('weight', 'ASC')->range(0, 60)->execute();
            foreach ($lStorage->loadMultiple($lids) as $lnk) {
              $items[] = [
                'id' => (int) $lnk->id(),
                'title' => (string) $lnk->getTitle(),
                'uri' => (string) ($lnk->get('link')->uri ?? ''),
                'weight' => (int) $lnk->getWeight(),
                'enabled' => (bool) $lnk->isEnabled(),
              ];
            }
          }
          $menus[] = ['id' => $mid, 'label' => (string) $m->label(), 'items' => $items];
        }
      } catch (\Throwable $e) {}
    }

    $backups = \Drupal::state()->get('wemanage_connector.design_backups', []);
    $bkList = [];
    if (is_array($backups)) {
      foreach ($backups as $bk) {
        $bkList[] = ['id' => $bk['id'] ?? '', 'created_at' => $bk['created_at'] ?? '', 'note' => $bk['note'] ?? ''];
      }
    }

    return new JsonResponse([
      'ok' => TRUE,
      'theme' => [
        'default' => $defaultTheme,
        'admin' => (string) ($themeCfg->get('admin') ?: 'claro'),
        'supports_primary_color' => ($defaultTheme === 'olivero' || $primaryColor !== ''),
      ],
      'identity' => [
        'name' => (string) ($siteCfg->get('name') ?: ''),
        'slogan' => (string) ($siteCfg->get('slogan') ?: ''),
        'logo_use_default' => (bool) $logoUseDefault,
        'logo_path' => $logoPath,
        'favicon_path' => $faviconPath,
      ],
      'colors' => [
        'base_primary_color' => $primaryColor,
      ],
      'blocks' => $blocks,
      'menus' => $menus,
      'backups' => $bkList,
    ]);
  }

  protected function createDesignBackup(string $note = ''): string {
    $siteCfg = \Drupal::config('system.site');
    $defaultTheme = (string) (\Drupal::config('system.theme')->get('default') ?: 'olivero');
    $tCfg = \Drupal::config($defaultTheme . '.settings');
    $bid = 'dr_' . time() . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
    $snap = [
      'id' => $bid,
      'created_at' => date('Y-m-d H:i:s'),
      'note' => $note,
      'theme' => $defaultTheme,
      'site_name' => (string) ($siteCfg->get('name') ?: ''),
      'site_slogan' => (string) ($siteCfg->get('slogan') ?: ''),
      'theme_settings' => $tCfg->getRawData(),
    ];
    $all = \Drupal::state()->get('wemanage_connector.design_backups', []);
    if (!is_array($all)) { $all = []; }
    array_unshift($all, $snap);
    if (count($all) > 10) { $all = array_slice($all, 0, 10); }
    \Drupal::state()->set('wemanage_connector.design_backups', $all);
    return $bid;
  }

  public function designSave(Request $request): JsonResponse {
    if ($err = $this->auth($request)) { return $err; }
    $b = $this->jsonBody($request);
    $backupId = $this->createDesignBackup('Before design save');

    $defaultTheme = (string) (\Drupal::config('system.theme')->get('default') ?: 'olivero');
    if (isset($b['identity']) && is_array($b['identity'])) {
      $siteEdit = \Drupal::configFactory()->getEditable('system.site');
      if (isset($b['identity']['name'])) { $siteEdit->set('name', trim((string) $b['identity']['name'])); }
      if (isset($b['identity']['slogan'])) { $siteEdit->set('slogan', trim((string) $b['identity']['slogan'])); }
      $siteEdit->save();

      $tEdit = \Drupal::configFactory()->getEditable($defaultTheme . '.settings');
      if (isset($b['identity']['logo_path'])) {
        $lp = trim((string) $b['identity']['logo_path']);
        $tEdit->set('logo.path', $lp);
        $tEdit->set('logo.use_default', $lp === '');
      }
      if (isset($b['identity']['favicon_path'])) {
        $fp = trim((string) $b['identity']['favicon_path']);
        $tEdit->set('favicon.path', $fp);
        $tEdit->set('favicon.use_default', $fp === '');
      }
      $tEdit->save();
    }

    if (isset($b['colors']) && is_array($b['colors']) && isset($b['colors']['base_primary_color'])) {
      $col = trim((string) $b['colors']['base_primary_color']);
      if ($col === '' || preg_match('/^#[0-9a-fA-F]{3,6}$/', $col)) {
        $tEdit = \Drupal::configFactory()->getEditable($defaultTheme . '.settings');
        $tEdit->set('base_primary_color', $col);
        $tEdit->save();
      }
    }

    \Drupal::service('cache_tags.invalidator')->invalidateTags(['config:system.site', 'config:' . $defaultTheme . '.settings', 'rendered']);
    $res = json_decode((string) $this->designGet($request)->getContent(), TRUE);
    $res['backup_id'] = $backupId;
    return new JsonResponse($res);
  }

  public function designRestore(Request $request): JsonResponse {
    if ($err = $this->auth($request)) { return $err; }
    $b = $this->jsonBody($request);
    $bid = (string) ($b['backup_id'] ?? '');
    $all = \Drupal::state()->get('wemanage_connector.design_backups', []);
    if (!is_array($all) || empty($all)) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Drupal connector: No design backups available.'], 404);
    }
    $target = NULL;
    if ($bid === '') { $target = $all[0]; }
    else { foreach ($all as $bk) { if (($bk['id'] ?? '') === $bid) { $target = $bk; break; } } }
    if (!$target) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Drupal connector: Backup not found.'], 404);
    }
    $this->createDesignBackup('Before restore to ' . ($target['id'] ?? ''));

    $siteEdit = \Drupal::configFactory()->getEditable('system.site');
    $siteEdit->set('name', $target['site_name'] ?? '')->set('slogan', $target['site_slogan'] ?? '')->save();
    $theme = (string) ($target['theme'] ?? 'olivero');
    if (isset($target['theme_settings']) && is_array($target['theme_settings'])) {
      \Drupal::configFactory()->getEditable($theme . '.settings')->setData($target['theme_settings'])->save();
    }
    \Drupal::service('cache_tags.invalidator')->invalidateTags(['config:system.site', 'config:' . $theme . '.settings', 'rendered']);
    return $this->designGet($request);
  }

  public function blockUpdate(Request $request, $id): JsonResponse {
    if ($err = $this->auth($request)) { return $err; }
    if (!\Drupal::entityTypeManager()->hasDefinition('block_content')) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Drupal connector: block_content module not enabled.'], 422);
    }
    $blk = \Drupal::entityTypeManager()->getStorage('block_content')->load((int) $id);
    if (!$blk) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Drupal connector: Block not found.'], 404);
    }
    $b = $this->jsonBody($request);
    $blk->setNewRevision(TRUE);
    if (isset($b['info'])) { $blk->set('info', trim((string) $b['info'])); }
    if (isset($b['body']) && $blk->hasField('body')) {
      $fmt = $blk->get('body')->format ?: 'basic_html';
      $blk->set('body', ['value' => (string) $b['body'], 'format' => $fmt]);
    }
    $blk->save();
    return new JsonResponse(['ok' => TRUE, 'id' => (int) $blk->id(), 'info' => (string) $blk->label()]);
  }

  public function menuSave(Request $request, $menu): JsonResponse {
    if ($err = $this->auth($request)) { return $err; }
    if (!\Drupal::entityTypeManager()->hasDefinition('menu_link_content')) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Drupal connector: menu_link_content module not enabled.'], 422);
    }
    $b = $this->jsonBody($request);
    $items = isset($b['items']) && is_array($b['items']) ? $b['items'] : [];
    $storage = \Drupal::entityTypeManager()->getStorage('menu_link_content');
    $updated = 0;
    foreach ($items as $idx => $it) {
      if (!is_array($it)) { continue; }
      $lid = (int) ($it['id'] ?? 0);
      if ($lid > 0) {
        $lnk = $storage->load($lid);
        if ($lnk && (string) $lnk->getMenuName() === (string) $menu) {
          if (isset($it['title'])) { $lnk->set('title', trim((string) $it['title'])); }
          if (isset($it['uri']) && $it['uri'] !== '') { $lnk->set('link', ['uri' => trim((string) $it['uri'])]); }
          $lnk->set('weight', isset($it['weight']) ? (int) $it['weight'] : $idx);
          if (isset($it['enabled'])) { $lnk->set('enabled', !empty($it['enabled'])); }
          $lnk->save();
          $updated++;
        }
      } elseif (!empty($it['title']) && !empty($it['uri'])) {
        $lnk = $storage->create([
          'title' => trim((string) $it['title']),
          'link' => ['uri' => trim((string) $it['uri'])],
          'menu_name' => (string) $menu,
          'weight' => isset($it['weight']) ? (int) $it['weight'] : $idx,
          'enabled' => !isset($it['enabled']) || !empty($it['enabled']),
        ]);
        $lnk->save();
        $updated++;
      }
    }
    return new JsonResponse(['ok' => TRUE, 'menu' => (string) $menu, 'updated' => $updated]);
  }


  /**
   * GET /api/wemanage/v1/maintenance/status
   * Returns Drupal core/module update status (honestly flagging Composer-managed sites),
   * maintenance mode state, PHP & Drupal versions, and cache info.
   */
  public function maintenanceStatus(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }

    $maintMode = (bool) \Drupal::state()->get('system.maintenance_mode', FALSE);
    $maintMsg = (string) (\Drupal::config('system.maintenance')->get('message') ?? '');

    // Detect Composer-managed installation (root or parent composer.json + vendor/composer/installed.json)
    $appRoot = \Drupal::root();
    $composerManaged = file_exists($appRoot . '/composer.json')
      || file_exists(dirname($appRoot) . '/composer.json')
      || file_exists(dirname($appRoot) . '/vendor/composer/installed.json')
      || file_exists($appRoot . '/vendor/composer/installed.json');

    $updates = [];
    $coreUpdate = NULL;
    $updateModuleEnabled = \Drupal::moduleHandler()->moduleExists('update');
    if ($updateModuleEnabled) {
      try {
        \Drupal::moduleHandler()->loadInclude('update', 'inc', 'update.compare');
        if ($request->query->getBoolean('force', FALSE) && function_exists('update_refresh')) {
          update_refresh();
        }
        $available = function_exists('update_get_available') ? update_get_available(TRUE) : [];
        $projects = (!empty($available) && function_exists('update_calculate_project_data'))
          ? update_calculate_project_data($available)
          : [];
        foreach ($projects as $name => $info) {
          $status = (int) ($info['status'] ?? 5);
          // 1 = NOT_SECURE, 2 = REVOKED, 3 = NOT_SUPPORTED, 4 = NOT_CURRENT, 5 = CURRENT
          $needsUpdate = in_array($status, [1, 2, 3, 4], TRUE);
          $isSecurity = ($status === 1 || $status === 2);
          $recommended = $info['recommended'] ?? ($info['latest_version'] ?? NULL);
          $item = [
            'slug' => (string) $name,
            'name' => (string) ($info['title'] ?? $name),
            'type' => ($name === 'drupal') ? 'core' : (string) ($info['project_type'] ?? 'module'),
            'current_version' => (string) ($info['existing_version'] ?? ''),
            'new_version' => $needsUpdate && $recommended ? (string) $recommended : NULL,
            'has_update' => $needsUpdate,
            'security' => $isSecurity,
            'status_code' => $status,
          ];
          if ($name === 'drupal' && $needsUpdate) {
            $coreUpdate = $item;
          } elseif ($needsUpdate) {
            $updates[] = $item;
          }
        }
      }
      catch (\Throwable $e) {
        // Non-fatal: still return core info & maintenance mode.
      }
    }

    return new JsonResponse([
      'ok' => TRUE,
      'source' => 'drupal_connector',
      'connector_version' => '1.2.2',
      'core_version' => \Drupal::VERSION,
      'php_version' => PHP_VERSION,
      'maintenance_mode' => $maintMode,
      'maintenance_msg' => $maintMsg,
      'composer_managed' => $composerManaged,
      'remote_updates_supported' => FALSE,
      'update_module_enabled' => $updateModuleEnabled,
      'core_update' => $coreUpdate,
      'updates' => $updates,
      'updates_count' => count($updates) + ($coreUpdate ? 1 : 0),
    ]);
  }

  /**
   * POST /api/wemanage/v1/maintenance/mode
   * Toggle Drupal system.maintenance_mode state and flush render/page caches.
   */
  public function maintenanceMode(Request $request): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }

    $data = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($data)) {
      $data = [];
    }
    $enabled = !empty($data['enabled']);
    \Drupal::state()->set('system.maintenance_mode', $enabled);
    if (isset($data['message']) && is_string($data['message'])) {
      \Drupal::configFactory()->getEditable('system.maintenance')
        ->set('message', trim($data['message']))
        ->save();
    }
    // Invalidate dynamic/page caches so visitors immediately see the change.
    try {
      \Drupal::service('cache_tags.invalidator')->invalidateTags(['rendered', 'config:system.maintenance']);
    }
    catch (\Throwable $e) {
    }

    return new JsonResponse([
      'ok' => TRUE,
      'source' => 'drupal_connector',
      'maintenance_mode' => (bool) \Drupal::state()->get('system.maintenance_mode', FALSE),
    ]);
  }

}
