<?php

namespace Drupal\wemanage_connector\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Flood\FloodInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Authenticates WEmanage API requests via API key + HMAC-SHA256 + Flood rate limiting.
 */
class WmAuthService {

  /**
   * The config factory.
   */
  protected ConfigFactoryInterface $configFactory;
  /**
   * The flood service used for rate limiting.
   */
  protected FloodInterface $flood;

  public function __construct(ConfigFactoryInterface $config_factory, FloodInterface $flood) {
    $this->configFactory = $config_factory;
    $this->flood = $flood;
  }

  /**
   * Validates incoming request. Returns NULL when valid, or a JsonResponse on error.
   */
  public function verify(Request $request): ?JsonResponse {
    $config = $this->configFactory->get('wemanage_connector.settings');
    $expectedKey = (string) $config->get('api_key');
    $expectedSecret = (string) $config->get('api_secret');

    if ($expectedKey === '' || $expectedSecret === '') {
      return new JsonResponse([
        'ok' => FALSE,
        'error' => 'not_configured',
        'message' => 'WEmanage Connector is not configured yet. Open /admin/config/services/wemanage-connector to generate keys.',
      ], 503);
    }

    // HTTPS awareness when enforce flag is enabled (skip localhost/loopback).
    $host = (string) $request->getHost();
    $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], TRUE);
    if ((bool) $config->get('require_https') && !$isLocal && !$request->isSecure()) {
      return new JsonResponse([
        'ok' => FALSE,
        'error' => 'https_required',
        'message' => 'HTTPS is required by WEmanage Connector settings on this Drupal site.',
      ], 403);
    }

    // Rate limiting: 120 requests per 60 seconds per client IP.
    $clientIp = (string) $request->getClientIp();
    if (!$this->flood->isAllowed('wemanage_connector.api', 120, 60, $clientIp)) {
      return new JsonResponse([
        'ok' => FALSE,
        'error' => 'rate_limited',
        'message' => 'Too many requests to WEmanage Connector API. Please wait a minute.',
      ], 429);
    }
    $this->flood->register('wemanage_connector.api', 60, $clientIp);

    // Accept X-WM-Key (preferred, survives Apache/CGI stripping Authorization) or Bearer fallback.
    $providedKey = (string) $request->headers->get('X-WM-Key', '');
    if ($providedKey === '') {
      $authHeader = (string) $request->headers->get('Authorization', '');
      if (stripos($authHeader, 'Bearer ') === 0) {
        $providedKey = trim(substr($authHeader, 7));
      }
    }

    if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
      return new JsonResponse([
        'ok' => FALSE,
        'error' => 'unauthorized',
        'message' => 'Invalid or missing X-WM-Key header.',
      ], 401);
    }

    // Verify HMAC-SHA256 signature and timestamp window (+-300s).
    $timestamp = (string) $request->headers->get('X-WM-Timestamp', '');
    $signature = (string) $request->headers->get('X-WM-Signature', '');

    if ($timestamp === '' || $signature === '' || !ctype_digit($timestamp)) {
      return new JsonResponse([
        'ok' => FALSE,
        'error' => 'missing_signature',
        'message' => 'Missing X-WM-Timestamp or X-WM-Signature headers.',
      ], 401);
    }

    if (abs(time() - (int) $timestamp) > 300) {
      return new JsonResponse([
        'ok' => FALSE,
        'error' => 'timestamp_expired',
        'message' => 'Request timestamp outside allowed 300-second window. Check server clock.',
      ], 401);
    }

    $method = strtoupper($request->getMethod());
    $path = $request->getPathInfo();
    $bodyHash = hash('sha256', (string) $request->getContent());
    $payload = $timestamp . '.' . $method . '.' . $path . '.' . $bodyHash;
    $expectedSig = hash_hmac('sha256', $payload, $expectedSecret);

    if (!hash_equals($expectedSig, strtolower($signature))) {
      return new JsonResponse([
        'ok' => FALSE,
        'error' => 'invalid_signature',
        'message' => 'HMAC-SHA256 signature mismatch. Verify API secret in WEmanage.',
      ], 403);
    }

    return NULL;
  }

}
