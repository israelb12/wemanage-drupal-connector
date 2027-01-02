<?php
namespace Drupal\wemanage_connector\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * WA-94: Media management (update alt/title, replace file in place, delete, usage).
 * List and upload are served by ApiController::mediaList / mediaUpload.
 * Every route authenticates with the WEmanage connector key/signature.
 */
class MediaApiController extends ControllerBase {

  protected function auth(Request $request): ?JsonResponse {
    /** @var \Drupal\wemanage_connector\Service\WmAuthService $svc */
    $svc = \Drupal::service('wemanage_connector.auth');
    return $svc->verify($request);
  }

  /** Resolve a media entity or file entity id to its file. */
  protected function resolveFile($id, &$media = NULL): ?File {
    $media = NULL;
    if (\Drupal::moduleHandler()->moduleExists('media')) {
      $m = Media::load($id);
      if ($m && $m->hasField('field_media_image') && !$m->get('field_media_image')->isEmpty()) {
        $f = $m->get('field_media_image')->entity;
        if ($f instanceof File) {
          $media = $m;
          return $f;
        }
      }
    }
    $f = File::load($id);
    return $f instanceof File ? $f : NULL;
  }

  public static function altFor(int $fid): string {
    return (string) (\Drupal::state()->get('wemanage_connector.media_alt.' . $fid) ?? '');
  }

  public function update(Request $request, $id): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $data = json_decode((string) $request->getContent(), TRUE) ?: [];
    $media = NULL;
    $file = $this->resolveFile($id, $media);
    if (!$file) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Media not found'], 404);
    }
    if ($media) {
      if (isset($data['title']) && $data['title'] !== '') {
        $media->setName((string) $data['title']);
      }
      if (isset($data['alt'])) {
        $item = $media->get('field_media_image')->first();
        $item->set('alt', (string) $data['alt']);
      }
      $media->save();
    }
    if (array_key_exists('alt', $data)) {
      \Drupal::state()->set('wemanage_connector.media_alt.' . (int) $file->id(), (string) $data['alt']);
    }
    if (!$media && isset($data['title']) && $data['title'] !== '') {
      \Drupal::state()->set('wemanage_connector.media_title.' . (int) $file->id(), (string) $data['title']);
    }
    return new JsonResponse(['ok' => TRUE, 'id' => (string) $id, 'fid' => (int) $file->id(), 'alt' => array_key_exists('alt', $data) ? (string) $data['alt'] : self::altFor((int) $file->id())]);
  }

  public function replace(Request $request, $id): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $data = json_decode((string) $request->getContent(), TRUE) ?: [];
    $b64 = (string) ($data['content_base64'] ?? $data['base64'] ?? '');
    if (strpos($b64, 'data:') === 0 && strpos($b64, ',') !== FALSE) {
      $b64 = substr($b64, strpos($b64, ',') + 1);
    }
    $bytes = base64_decode($b64, TRUE);
    if ($bytes === FALSE || strlen($bytes) === 0 || strlen($bytes) > 8 * 1024 * 1024) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Invalid or oversized file (max 8MB)'], 422);
    }
    $file = $this->resolveFile($id);
    if (!$file) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'File not found'], 404);
    }
    $real = \Drupal::service('file_system')->realpath($file->getFileUri());
    if (!$real || @file_put_contents($real, $bytes) === FALSE) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Write failed'], 500);
    }
    clearstatcache(TRUE, $real);
    $file->setSize(strlen($bytes));
    $file->save();
    if (\Drupal::moduleHandler()->moduleExists('image')) {
      \Drupal::service('image.factory')->get($file->getFileUri());
      try {
        \Drupal\image\Entity\ImageStyle::loadMultiple();
        foreach (\Drupal\image\Entity\ImageStyle::loadMultiple() as $style) {
          $style->flush($file->getFileUri());
        }
      }
      catch (\Throwable $e) {
      }
    }
    return new JsonResponse(['ok' => TRUE, 'id' => (string) $id, 'fid' => (int) $file->id(), 'size' => strlen($bytes), 'url' => \Drupal::service('file_url_generator')->generateAbsoluteString($file->getFileUri())]);
  }

  public function delete(Request $request, $id): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $media = NULL;
    $file = $this->resolveFile($id, $media);
    if ($media) {
      $media->delete();
      if ($file && !$file->isPermanent()) {
        $file->delete();
      }
      return new JsonResponse(['ok' => TRUE, 'deleted' => (string) $id]);
    }
    if ($file) {
      $usage = \Drupal::service('file.usage')->listUsage($file);
      $file->delete();
      \Drupal::state()->delete('wemanage_connector.media_alt.' . (int) $id);
      return new JsonResponse(['ok' => TRUE, 'deleted' => (string) $id, 'had_usage' => !empty($usage)]);
    }
    return new JsonResponse(['ok' => FALSE, 'error' => 'Media not found'], 404);
  }

  public function usage(Request $request, $id): JsonResponse {
    if ($err = $this->auth($request)) {
      return $err;
    }
    $usage = [];
    $file = $this->resolveFile($id);
    if ($file) {
      $list = \Drupal::service('file.usage')->listUsage($file);
      foreach ($list as $mod => $types) {
        foreach ($types as $etype => $ids) {
          foreach ($ids as $eid => $cnt) {
            $title = ucfirst($etype) . ' #' . $eid;
            try {
              if (\Drupal::entityTypeManager()->hasDefinition($etype)) {
                $e = \Drupal::entityTypeManager()->getStorage($etype)->load($eid);
                if ($e && $e->label()) {
                  $title = (string) $e->label();
                }
              }
            }
            catch (\Throwable $ex) {
            }
            $usage[] = ['type' => $etype, 'id' => (string) $eid, 'title' => $title, 'module' => $mod];
          }
        }
      }
      // Content that references the file URL directly in a text field.
      $fname = $file->getFilename();
      if ($fname !== '' && \Drupal::entityTypeManager()->hasDefinition('node')) {
        try {
          $nids = \Drupal::entityQuery('node')->accessCheck(FALSE)->range(0, 20)->execute();
          foreach (\Drupal\node\Entity\Node::loadMultiple($nids) as $n) {
            foreach ($n->getFields() as $fname2 => $field) {
              if (strpos((string) $field->getString(), $fname) !== FALSE && strpos($fname2, 'body') === 0) {
                $usage[] = ['type' => 'node', 'id' => (string) $n->id(), 'title' => (string) $n->label()];
                break;
              }
            }
          }
        }
        catch (\Throwable $ex) {
        }
      }
    }
    return new JsonResponse(['ok' => TRUE, 'usage' => $usage, 'known' => TRUE]);
  }

}
