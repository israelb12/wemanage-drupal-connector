<?php

namespace Drupal\wemanage_connector\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configuration form for WEmanage Connector (/admin/config/services/wemanage-connector).
 */
class SettingsForm extends ConfigFormBase {

  /**
   * Returns the editable config names.
   */
  protected function getEditableConfigNames(): array {
    return ['wemanage_connector.settings'];
  }

  /**
   * Returns the form ID.
   */
  public function getFormId(): string {
    return 'wemanage_connector_settings_form';
  }

  /**
   * Builds the WEmanage Connector settings form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('wemanage_connector.settings');
    $apiKey = (string) $config->get('api_key');
    $apiSecret = (string) $config->get('api_secret');
    $webhookSecret = (string) $config->get('webhook_secret');
    $siteUrl = \Drupal::request()->getSchemeAndHttpHost();

    if ($apiKey === '' || $apiSecret === '') {
      $apiKey = 'wmdr_' . bin2hex(random_bytes(16));
      $apiSecret = bin2hex(random_bytes(24));
      $webhookSecret = $webhookSecret ?: bin2hex(random_bytes(20));
      $this->configFactory()->getEditable('wemanage_connector.settings')
        ->set('api_key', $apiKey)
        ->set('api_secret', $apiSecret)
        ->set('webhook_secret', $webhookSecret)
        ->save();
    }

    $connectPayload = base64_encode(json_encode([
      'v' => 1,
      'platform' => 'drupal',
      'url' => $siteUrl,
      'key' => $apiKey,
      'secret' => $apiSecret,
      'webhook_secret' => $webhookSecret,
    ], JSON_UNESCAPED_SLASHES));
    $connectCode = 'WMDR1-' . $connectPayload;

    $moduleHandler = \Drupal::moduleHandler();
    $webformOn = $moduleHandler->moduleExists('webform');
    $contactOn = $moduleHandler->moduleExists('contact');
    $jsonApiOn = $moduleHandler->moduleExists('jsonapi');

    $form['status_box'] = [
      '#type' => 'details',
      '#title' => $this->t('Connection Status & Quick Connect Code'),
      '#open' => TRUE,
    ];

    $form['status_box']['summary'] = [
      '#markup' => '<p><strong>' . $this->t('Drupal:') . '</strong> ' . \Drupal::VERSION
      . ' &nbsp;|&nbsp; <strong>' . $this->t('PHP:') . '</strong> ' . PHP_VERSION
      . ' &nbsp;|&nbsp; <strong>' . $this->t('Webform:') . '</strong> ' . ($webformOn ? $this->t('Detected') : $this->t('Not installed'))
      . ' &nbsp;|&nbsp; <strong>' . $this->t('Core Contact:') . '</strong> ' . ($contactOn ? $this->t('Enabled') : $this->t('Disabled'))
      . ' &nbsp;|&nbsp; <strong>' . $this->t('JSON:API:') . '</strong> ' . ($jsonApiOn ? $this->t('Enabled') : $this->t('Optional'))
      . '</p>',
    ];

    $form['status_box']['connect_code'] = [
      '#type' => 'textarea',
      '#title' => $this->t('WEmanage Connect Code (copy & paste into WEmanage app)'),
      '#default_value' => $connectCode,
      '#rows' => 3,
      '#attributes' => ['readonly' => 'readonly', 'onclick' => 'this.select()'],
      '#description' => $this->t('Paste this code into WEmanage → Connect Site → Other Platform → Drupal. Or copy the Site URL, API Key, and API Secret below.'),
    ];

    $form['credentials'] = [
      '#type' => 'details',
      '#title' => $this->t('API Credentials (HMAC-SHA256)'),
      '#open' => TRUE,
    ];

    $form['credentials']['api_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('API Key'),
      '#default_value' => $apiKey,
      '#required' => TRUE,
    ];

    $form['credentials']['api_secret'] = [
      '#type' => 'textfield',
      '#title' => $this->t('API Secret'),
      '#default_value' => $apiSecret,
      '#required' => TRUE,
    ];

    $form['credentials']['regenerate'] = [
      '#type' => 'submit',
      '#value' => $this->t('Generate New API Key & Secret'),
      '#submit' => ['::regenerateKeys'],
      '#limit_validation_errors' => [],
    ];

    $form['features'] = [
      '#type' => 'details',
      '#title' => $this->t('Leads, Webhooks & Visitor Statistics'),
      '#open' => TRUE,
    ];

    $form['features']['enable_webform_leads'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Capture Webform submissions and push to WEmanage Leads'),
      '#default_value' => (bool) $config->get('enable_webform_leads'),
    ];

    $form['features']['enable_contact_leads'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Capture Core Contact form messages and push to WEmanage Leads'),
      '#default_value' => (bool) $config->get('enable_contact_leads'),
    ];

    $form['features']['enable_analytics'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable lightweight privacy-friendly visitor statistics (page views, visitors, top pages, referrers/UTM, devices)'),
      '#default_value' => (bool) $config->get('enable_analytics'),
    ];

    $form['features']['require_https'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Require HTTPS for incoming API requests (recommended in production)'),
      '#default_value' => (bool) $config->get('require_https'),
    ];

    $form['features']['webhook_url'] = [
      '#type' => 'url',
      '#title' => $this->t('WEmanage Webhook URL'),
      '#default_value' => $config->get('webhook_url') ?: 'https://run.wemanage.app/api/wm/drupal/webhook',
    ];

    $form['features']['webhook_secret'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Webhook Signing Secret'),
      '#default_value' => $webhookSecret,
    ];

    $form['features']['connection_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('WEmanage Connection Key (auto-filled when connected)'),
      '#default_value' => (string) $config->get('connection_key'),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * Generates a new API key and secret.
   */
  public function regenerateKeys(array &$form, FormStateInterface $form_state): void {
    $this->configFactory()->getEditable('wemanage_connector.settings')
      ->set('api_key', 'wmdr_' . bin2hex(random_bytes(16)))
      ->set('api_secret', bin2hex(random_bytes(24)))
      ->set('webhook_secret', bin2hex(random_bytes(20)))
      ->save();
    $this->messenger()->addStatus($this->t('Generated new WEmanage API Key, API Secret, and Webhook Secret. Update your connection in WEmanage.'));
  }

  /**
   * Saves the submitted settings.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->configFactory()->getEditable('wemanage_connector.settings')
      ->set('api_key', trim((string) $form_state->getValue('api_key')))
      ->set('api_secret', trim((string) $form_state->getValue('api_secret')))
      ->set('webhook_url', trim((string) $form_state->getValue('webhook_url')))
      ->set('webhook_secret', trim((string) $form_state->getValue('webhook_secret')))
      ->set('connection_key', trim((string) $form_state->getValue('connection_key')))
      ->set('enable_webform_leads', (bool) $form_state->getValue('enable_webform_leads'))
      ->set('enable_contact_leads', (bool) $form_state->getValue('enable_contact_leads'))
      ->set('enable_analytics', (bool) $form_state->getValue('enable_analytics'))
      ->set('require_https', (bool) $form_state->getValue('require_https'))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
