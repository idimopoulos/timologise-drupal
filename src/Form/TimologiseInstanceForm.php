<?php

declare(strict_types=1);

namespace Drupal\timologise\Form;

use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\timologise\Service\ClientFactory;
use Drupal\timologise\Service\InstanceRepository;
use Drupal\timologise\Service\TaxRateRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use TimologiseOnline\Client\TimologiseException;
use TimologiseOnline\Document\DocumentType;
use TimologiseOnline\Tax\VatCategories;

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

    $form['auto_issue'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Issue automatically'),
      '#default_value' => $instance->issuesAutomatically(),
      '#description' => $this->t('At checkout completion or when the payment completes, as each gateway says. Untick when the site decides the moment itself and calls the module (journal9).'),
    ];

    $form['reference_prefix'] = [
      '#type' => 'textfield',
      '#title' => $this->t('External reference prefix'),
      '#default_value' => $instance->getReferencePrefix(),
      '#maxlength' => 96,
      '#description' => $this->t('What every document this site drafts is known by at the instance, before "order-&lt;id&gt;". Empty: <code>drupal:@id:</code>. Keep it once documents exist: a repeat under the same reference is answered with the same draft.', ['@id' => $instance->id() ?? '<id>']),
    ];

    $form['payment'] = [
      '#type' => 'details',
      '#tree' => TRUE,
      '#title' => $this->t('Which gateway is which payment method'),
      '#open' => TRUE,
      '#description' => $this->t('What AADE is told about how the customer paid. Bank transfer (the manual plugin) is suggested as 1, any other gateway, an online card, as 7.'),
    ];

    $form['payment']['map'] = $this->paymentMap($instance);

    $form['payment']['default_payment_method'] = [
      '#type' => 'select',
      '#title' => $this->t('An order with no gateway'),
      '#options' => $this->paymentMethods(),
      '#empty_option' => $this->t('Send none (the API records cash)'),
      '#default_value' => $instance->getDefaultPaymentMethod(),
    ];

    $form['documents'] = [
      '#type' => 'details',
      '#tree' => TRUE,
      '#title' => $this->t('VAT and income classification per document type'),
      '#open' => TRUE,
      '#description' => $this->t('A category charging no VAT needs an exemption category, and one charging VAT cannot have one: the instance refuses either. With no VAT category the tax rate map below decides. With no classification category each line is goods (category1_1) or services (category1_3). A credit note carries the classification of the document it cancels.'),
    ];

    $form['documents']['settings'] = $this->documentSettings($instance);

    $form['series'] = [
      '#type' => 'details',
      // Without it the maps of every section share one name and overwrite
      // each other.
      '#tree' => TRUE,
      '#title' => $this->t('Which series issues which document'),
      '#open' => TRUE,
      '#description' => $this->t('The module never names a document type — it names a series, and the series carries the type.'),
    ];

    $form['series']['map'] = $this->seriesMap($instance);

    $form['vat'] = [
      '#type' => 'details',
      '#tree' => TRUE,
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
      $label = $one->code . ' — ' . ($one->label ?? $one->invoiceType);
      $byType[$one->invoiceType][$one->id] = $one->archived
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
        // Commerce holds a fraction ("0.24"); the library reads 24.
        $suggested = VatCategories::forPercentage((float) $percentage * 100);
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
   * The document types a shop can produce, from the library.
   *
   * @return array
   *   Document type => a sentence describing it.
   */
  protected function documentTypes(): array {
    return DocumentType::all();
  }

  /**
   * AADE's payment methods.
   *
   * @return array
   *   Code => label.
   */
  protected function paymentMethods(): array {
    return [
      1 => $this->t('1 — Payment account in Greece (bank transfer)'),
      2 => $this->t('2 — Payment account abroad'),
      3 => $this->t('3 — Cash'),
      4 => $this->t('4 — Cheque'),
      5 => $this->t('5 — On credit'),
      6 => $this->t('6 — Web banking'),
      7 => $this->t('7 — POS / e-POS (card)'),
      8 => $this->t('8 — IRIS instant payment'),
    ];
  }

  /**
   * One payment method select per payment gateway.
   *
   * @return array
   *   A form element.
   */
  protected function paymentMap(TimologiseInstance $instance): array {
    if (!$this->entityTypeManager->hasDefinition('commerce_payment_gateway')) {
      return [
        '#type' => 'item',
        '#markup' => $this->t('Commerce Payment is not installed: every order takes the method below.'),
      ];
    }

    $map = ['#tree' => TRUE];
    $saved = $instance->getPaymentMethods();

    foreach ($this->entityTypeManager->getStorage('commerce_payment_gateway')->loadMultiple() as $id => $gateway) {
      $plugin = method_exists($gateway, 'getPluginId') ? (string) $gateway->getPluginId() : NULL;

      $map[$id] = [
        '#type' => 'select',
        '#title' => $this->t('@gateway (@plugin)', ['@gateway' => $gateway->label(), '@plugin' => $plugin ?? '?']),
        '#options' => $this->paymentMethods(),
        '#default_value' => $saved[$id] ?? TimologiseInstance::suggestPaymentMethod($plugin),
      ];
    }

    return $map;
  }

  /**
   * VAT, exemption and classification per document type.
   *
   * @return array
   *   A form element.
   */
  protected function documentSettings(TimologiseInstance $instance): array {
    $element = [
      '#type' => 'table',
      '#header' => [
        $this->t('Document'),
        $this->t('VAT category'),
        $this->t('Exemption category'),
        $this->t('Income classification type'),
        $this->t('Income classification category'),
      ],
      '#tree' => TRUE,
    ];

    foreach (array_keys(TimologiseInstance::DEFAULT_DOCUMENT_SETTINGS) as $type) {
      $settings = $instance->documentSettingsFor((string) $type);
      $element[$type] = [
        'label' => ['#plain_text' => $type . ' — ' . (DocumentType::all()[$type] ?? '')],
        'vat_category' => [
          '#type' => 'select',
          '#title' => $this->t('VAT category'),
          '#title_display' => 'invisible',
          '#options' => VatCategories::all(),
          '#empty_option' => $this->t('From the tax rate map'),
          '#default_value' => $settings['vat_category'],
        ],
        'vat_exemption_category' => [
          '#type' => 'number',
          '#title' => $this->t('Exemption category'),
          '#title_display' => 'invisible',
          '#min' => 1,
          '#max' => 31,
          '#default_value' => $settings['vat_exemption_category'],
        ],
        'income_classification_type' => [
          '#type' => 'textfield',
          '#title' => $this->t('Income classification type'),
          '#title_display' => 'invisible',
          '#size' => 12,
          '#default_value' => $settings['income_classification_type'],
        ],
        'income_classification_category' => [
          '#type' => 'textfield',
          '#title' => $this->t('Income classification category'),
          '#title_display' => 'invisible',
          '#size' => 12,
          '#default_value' => $settings['income_classification_category'],
        ],
      ];
    }

    return $element;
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

    // A 0% category without an exemption is refused by the instance after
    // the order is placed; refused here instead, while somebody is looking.
    foreach ((array) ($form_state->getValue(['documents', 'settings']) ?: []) as $type => $settings) {
      foreach (TimologiseInstance::documentSettingsProblems((string) $type, (array) $settings) as $problem) {
        $form_state->setErrorByName('documents][settings][' . $type, $problem);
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
    $instance->setPaymentMethods((array) ($form_state->getValue(['payment', 'map']) ?: []));
    $default = $form_state->getValue(['payment', 'default_payment_method']);
    $instance->set('default_payment_method', $default === '' || $default === NULL ? NULL : (int) $default);
    $instance->setDocumentSettings((array) ($form_state->getValue(['documents', 'settings']) ?: []));
    $instance->set('auto_issue', (bool) $form_state->getValue('auto_issue'));
    $instance->set('reference_prefix', trim((string) $form_state->getValue('reference_prefix')));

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
