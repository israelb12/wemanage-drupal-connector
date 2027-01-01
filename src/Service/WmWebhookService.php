<?php

namespace Drupal\wemanage_connector\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use GuzzleHttp\ClientInterface;

/**
 * Dispatches HMAC-SHA256 signed webhooks from Drupal to WEmanage.
 */
class WmWebhookService {

  /**
   * The config factory.
   */
  protected ConfigFactoryInterface $configFactory;
  /**
   * The HTTP client.
   */
  protected ClientInterface $httpClient;
  /**
   * The logger channel factory.
   */
  protected LoggerChannelFactoryInterface $loggerFactory;

  public function __construct(
    ConfigFactoryInterface $config_factory,
    ClientInterface $http_client,
    LoggerChannelFactoryInterface $logger_factory,
  ) {
    $this->configFactory = $config_factory;
    $this->httpClient = $http_client;
    $this->loggerFactory = $logger_factory;
  }

  /**
   * Sends a lead payload to WEmanage.
   */
  public function sendLead(array $leadData): array {
    return $this->dispatch('lead.created', $leadData);
  }

  /**
   * Sends any signed event to the configured WEmanage webhook endpoint.
   */
  public function dispatch(string $event, array $data): array {
    $config = $this->configFactory->get('wemanage_connector.settings');
    $url = trim((string) $config->get('webhook_url'));
    $secret = (string) $config->get('webhook_secret');
    $apiKey = (string) $config->get('api_key');
    $connectionKey = trim((string) $config->get('connection_key'));

    if ($url === '' || $secret === '') {
      return ['ok' => FALSE, 'error' => 'Webhook URL or secret not configured.'];
    }

    $siteName = (string) $this->configFactory->get('system.site')->get('name');
    $payload = [
      'event' => $event,
      'platform' => 'drupal',
      'site_name' => $siteName,
      'connection_key' => $connectionKey,
      'api_key' => $apiKey,
      'timestamp' => time(),
      'data' => $data,
    ];

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ts = (string) $payload['timestamp'];
    $sig = hash_hmac('sha256', $ts . '.' . $json, $secret);

    try {
      $response = $this->httpClient->request('POST', $url, [
        'timeout' => 8,
        'connect_timeout' => 4,
        'headers' => [
          'Content-Type' => 'application/json',
          'Accept' => 'application/json',
          'X-WM-Event' => $event,
          'X-WM-Timestamp' => $ts,
          'X-WM-Signature' => $sig,
          'X-WM-Key' => $apiKey,
        ],
        'body' => $json,
      ]);
      return [
        'ok' => $response->getStatusCode() >= 200 && $response->getStatusCode() < 300,
        'status' => $response->getStatusCode(),
      ];
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('wemanage_connector')->warning('Webhook @event failed: @msg', [
        '@event' => $event,
        '@msg' => $e->getMessage(),
      ]);
      return ['ok' => FALSE, 'error' => $e->getMessage()];
    }
  }

}
