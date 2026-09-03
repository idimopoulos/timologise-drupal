<?php

declare(strict_types=1);

namespace Drupal\timologise\Form;

use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\timologise\Exception\TimologiseException;
use Drupal\timologise\Service\ClientFactory;
use Drupal\timologise\Service\InstanceRepository;
use Drupal\timologise\Service\TaxRateRepository;
use Drupal\timologise\Service\VatCategories;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configures one business.
 *
 * The series map is the substance of this form, and it is built from the API
 * rather than typed: a series id copied out of another system is a number
 * nobody can check, and getting it wrong means documents issued under the
 * wrong type — which cannot be corrected, only credited.
 */
class TimologiseInstanceForm extends EntityForm {

  public function __construct(
    protected ClientFactory $clientFactory,
    protected InstanceRepository $instances,
    protected TaxRateRepository $taxRates,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static(
      $container->get('timologise.client_factory'),
      $container->get('timologise.instances'),
      $container->get('timologise.tax_rates'),
    );

    // Set rather than promoted: EntityForm already declares this property, and
    // redeclaring it in the constructor shadows the parent's with a narrower
    // type that PHPStan will not accept.
    $form->setEntityTypeManager($container->get('entity_type.manager'));

    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array $form
   *   The form structure.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   The form structure.
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    /** @var \Drupal\timologise\Entity\TimologiseInstance $instance */
    $instance = $this->entity;

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Name'),
      '#default_value' => $instance->label(),
      '#required' => TRUE,
      '#description' => $this->t('How this business is referred to here. The name AADE holds is on the instance itself.'),
    ];

    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $instance->id(),
      '#machine_name' => ['exists' => [$this, 'instanceExists']],
      '#disabled' => !$instance->isNew(),
    ];

    $form['base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Instance URL'),
      '#default_value' => $instance->getBaseUrl(),
      '#required' => TRUE,
      '#description' => $this->t('For example https://acme.timologise.online — without /api.'),
    ];

    $form['key'] = [
      '#type' => 'key_select',
      '#title' => $this->t('API token'),
      '#default_value' => $instance->getKeyId(),
      '#required' => TRUE,
      '#description' => $this->t('The key holding the token. Issue one with <code>php artisan api:token</code> on the instance. Tokens are shown once and stored hashed, so a lost one is reissued rather than recovered.'),
    ];

    $form['stores'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Stores'),
      '#options' => $this->storeOptions($instance),
      '#default_value' => $instance->getStoreUuids(),
      '#description' => $this->t('Orders in these stores are issued through this business. A store already claimed by another business cannot be chosen here.'),
    ];

    $form['issue_on'] = [
      '#type' => 'select',
      '#title' => $this->t('Issue on'),
      '#options' => [
        'place' => $this->t('Checkout completion (required by law)'),
        'payment' => $this->t('Payment received'),
      ],
      '#default_value' => $instance->getIssueOn(),
      '#description' => $this->t('Greek law requires the document at the time of supply, which for a shop is checkout completion. Moving it later is a decision about compliance, not convenience.'),
    ];

    $form['series'] = [
      '#type' => 'details',
      '#title' => $this->t('Which series issues which document'),
      '#open' => TRUE,
      '#description' => $this->t('The module never names a document type — it names a series, and the series carries the type.'),
    ];

    $form['series']['map'] = $this->seriesMap($instance);

    $form['vat'] = [
      '#type' => 'details',
      '#title' => $this->t('Which tax rate is which VAT category'),
      '#open' => TRUE,
      '#description' => $this->t('AADE reads a category number, Commerce charges a percentage. A rate left unmapped stops the order rather than being guessed at — a wrong VAT category is a wrong return, and the document cannot be corrected afterwards.'),
    ];

    $form['vat']['map'] = $this->vatMap($instance);

    $form['timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Timeout (seconds)'),
      '#default_value' => $instance->getTimeout(),
      '#min' => 5,
      '#max' => 120,
    ];

    return $form;
  }

  /**
   * The series the instance holds, asked for as the form is built.
   *
   * @return array
   *   A form element.
   *
   *   A saved map pointing at a series that has since been archived is shown
   *   rather than silently dropped: the merchant needs to know why documents
   *   stopped being issued, and an empty select does not tell them.
   */
  protected function seriesMap(TimologiseInstance $instance): array {
    if ($instance->getBaseUrl() === '' || $instance->getKeyId() === '') {
      return [
        '#type' => 'item',
        '#markup' => $this->t('Save the instance URL and token first, then the series can be listed.'),
      ];
    }

    try {
      $series = $this->clientFactory->forInstance($instance)->listSeries(includeArchived: TRUE);
    }
    catch (TimologiseException $e) {
      return [
        '#type' => 'item',
        '#markup' => $this->t('Could not reach the instance to list its series: @reason', ['@reason' => $e->getMessage()]),
      ];
    }

    $byType = [];

    foreach ($series as $one) {
      $label = $one['code'] . ' — ' . $one['invoice_type_label_en'];
      $byType[$one['invoice_type']][$one['id']] = $one['archived']
        ? $this->t('@label (archived)', ['@label' => $label])
        : $label;
    }

    $map = ['#tree' => TRUE];
    $saved = $instance->getSeriesMap();

    foreach ($this->documentTypes() as $type => $description) {
      $options = $byType[$type] ?? [];

      $map[$type] = [
        '#type' => 'select',
        '#title' => $this->t('@type — @description', ['@type' => $type, '@description' => $description]),
        '#options' => $options,
        '#empty_option' => $options === []
          ? $this->t('No series on the instance issues this type')
          : $this->t('Do not issue this type'),
        '#default_value' => $saved[$type] ?? NULL,
        '#disabled' => $options === [],
      ];
    }

    return $map;
  }

  /**
   * Which Commerce tax rate stands for which myDATA VAT category.
   *
   * Preselected from the percentage where one matches — 24% is almost certainly
   * category 1 — but never saved without somebody looking. A guess accepted
   * silently is a wrong return.
   *
   * @param \Drupal\timologise\Entity\TimologiseInstance $instance
   *   The business being configured.
   *
   * @return array
   *   A form element.
   */
  protected function vatMap(TimologiseInstance $instance): array {
    $rates = $this->taxRates->all();

    if ($rates === []) {
      return [
        '#type' => 'item',
        '#markup' => $this->t('No tax rates are configured. Set up a tax type in Commerce first, or every line will be refused.'),
      ];
    }

    $map = ['#tree' => TRUE];
    $saved = $instance->getVatCategories();
    $options = VatCategories::all();

    foreach ($rates as $id => $label) {
      $suggested = NULL;
      $percentage = $this->taxRates->percentageOf($id);

      if ($percentage !== NULL) {
        $suggested = VatCategories::forPercentage($percentage);
      }

      $map[$id] = [
        '#type' => 'select',
        '#title' => $label,
        '#options' => $options,
        '#empty_option' => $this->t('Not mapped — orders using this rate will not be issued'),
        '#default_value' => $saved[$id] ?? $suggested,
      ];
    }

    return $map;
  }

  /**
   * The document types a shop can produce.
   *
   * A subset of what AADE defines.
   *
   * @return array
   *   Document type => a sentence describing it.
   */
  protected function documentTypes(): array {
    return [
      '1.1' => (string) $this->t('Sales invoice, to a Greek business'),
      '2.1' => (string) $this->t('Service invoice, to a Greek business'),
      '1.2' => (string) $this->t('Sales invoice, intra-community supply'),
      '2.2' => (string) $this->t('Service invoice, intra-community services'),
      '1.3' => (string) $this->t('Sales invoice, third country'),
      '2.3' => (string) $this->t('Service invoice, third country'),
      '11.1' => (string) $this->t('Retail receipt, goods'),
      '11.2' => (string) $this->t('Retail receipt, services'),
      '5.1' => (string) $this->t('Credit note against an invoice'),
      '11.4' => (string) $this->t('Credit note against a retail receipt'),
    ];
  }

  /**
   * The stores available to this business.
   *
   * @return array
   *   Store UUID => label.
   */
  protected function storeOptions(TimologiseInstance $instance): array {
    $claimed = $this->instances->storesClaimedByOthers($instance->isNew() ? NULL : $instance);
    $options = [];

    foreach ($this->entityTypeManager->getStorage('commerce_store')->loadMultiple() as $store) {
      $uuid = $store->uuid();

      $options[$uuid] = isset($claimed[$uuid])
        ? (string) $this->t('@store — already issued by @other', [
          '@store' => $store->label(),
          '@other' => $claimed[$uuid],
        ])
        : (string) $store->label();
    }

    return $options;
  }

  /**
   * {@inheritdoc}
   *
   * @param array $form
   *   The form structure. The keys are left open: a by-ref parameter cannot
   *   promise more than the parent declares, because the caller writes back
   *   into it.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    // Two businesses claiming one store would make which ΑΦΜ a document is
    // issued under depend on load order, which is not a thing to debug later.
    /** @var \Drupal\timologise\Entity\TimologiseInstance $instance */
    $instance = $this->entity;

    $claimed = $this->instances->storesClaimedByOthers($instance->isNew() ? NULL : $instance);

    foreach (array_filter((array) $form_state->getValue('stores')) as $uuid) {
      if (isset($claimed[$uuid])) {
        $form_state->setErrorByName('stores', $this->t(
          'That store already issues through @other. A store belongs to one business.',
          ['@other' => $claimed[$uuid]],
        ));
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array $form
   *   The form structure.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    /** @var \Drupal\timologise\Entity\TimologiseInstance $instance */
    $instance = $this->entity;

    $instance->set('stores', array_values(array_filter((array) $form_state->getValue('stores'))));
    $instance->setSeriesMap((array) ($form_state->getValue(['series', 'map']) ?: []));
    $instance->setVatCategories((array) ($form_state->getValue(['vat', 'map']) ?: []));

    $status = $instance->save();

    $this->messenger()->addStatus($this->t('Saved @label.', ['@label' => $instance->label()]));
    $form_state->setRedirectUrl($instance->toUrl('collection'));

    return $status;
  }

  /**
   * Whether a business already uses this machine name.
   */
  public function instanceExists(string $id): bool {
    return (bool) $this->entityTypeManager->getStorage('timologise_instance')->load($id);
  }

}
