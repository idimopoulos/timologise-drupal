<?php

declare(strict_types=1);

namespace Drupal\timologise\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\timologise\Form\TimologiseInstanceDeleteForm;
use Drupal\timologise\Form\TimologiseInstanceForm;
use Drupal\timologise\TimologiseInstanceListBuilder;
use TimologiseOnline\Issue\ExternalReference;
use TimologiseOnline\Tax\VatCategories;

/**
 * One business on timologise.online, and the stores that issue through it.
 *
 * Modelled as a business rather than as settings hung on a store because that
 * is what the other side actually is: a tenant with its own ΑΦΜ, its own token
 * and its own numbering series. A shop with two stores under one ΑΦΜ has one of
 * these; two stores under two ΑΦΜ have two. Settings attached directly to a
 * store could only express the second, and would quietly duplicate a token
 * across the first.
 *
 * The same arrangement Commerce uses for payment gateways, for the same reason.
 */
#[ConfigEntityType(
  id: 'timologise_instance',
  label: new TranslatableMarkup('Timologise business'),
  label_collection: new TranslatableMarkup('Timologise businesses'),
  label_singular: new TranslatableMarkup('timologise business'),
  label_plural: new TranslatableMarkup('timologise businesses'),
  config_prefix: 'instance',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'uuid' => 'uuid',
    'status' => 'status',
  ],
  handlers: [
    'list_builder' => TimologiseInstanceListBuilder::class,
    'form' => [
      'add' => TimologiseInstanceForm::class,
      'edit' => TimologiseInstanceForm::class,
      'delete' => TimologiseInstanceDeleteForm::class,
    ],
    // Without it the links below had no routes: the settings pages were 404.
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/commerce/config/timologise',
    'add-form' => '/admin/commerce/config/timologise/add',
    'edit-form' => '/admin/commerce/config/timologise/{timologise_instance}',
    'delete-form' => '/admin/commerce/config/timologise/{timologise_instance}/delete',
  ],
  admin_permission: 'administer timologise',
  config_export: [
    'id',
    'label',
    'status',
    'base_url',
    'key',
    'stores',
    'series',
    'vat_categories',
    'issue_on',
    'auto_issue',
    'timeout',
    'reference_prefix',
    'payment_methods',
    'default_payment_method',
    'document_settings',
  ],
)]
class TimologiseInstance extends ConfigEntityBase {

  /**
   * The machine name.
   *
   * @var string
   */
  protected string $id;

  /**
   * The name this business is known by here.
   *
   * @var string
   */
  protected string $label;

  /**
   * The timologise.online instance, e.g. https://acme.timologise.online.
   */
  protected string $base_url = '';

  /**
   * The id of a key holding the API token — never the token itself.
   */
  protected string $key = '';

  /**
   * UUIDs of the Commerce stores that issue through this business.
   *
   * By uuid rather than id: stores are content, and their ids differ between
   * a developer's database and production, which would silently repoint a
   * deployed configuration at the wrong shop.
   *
   * @var string[]
   */
  protected array $stores = [];

  /**
   * Which series issues which document type.
   *
   * A list of ['type' => '1.1', 'series_id' => 7] rather than a map keyed by
   * type, because **Drupal configuration keys cannot contain a dot** and every
   * myDATA document type has one. Keyed by type this silently refused to save
   * with "1.1 key contains a dot which is not supported". As a value the dot
   * is just a character.
   *
   * @var array[]
   */
  protected array $series = [];

  /**
   * Which Commerce tax rate maps to which myDATA VAT category.
   *
   * Shaped as a list for the same reason, and for the same hazard: a tax rate
   * id is a machine name today, but nothing stops one carrying a dot tomorrow.
   *
   * @var array[]
   */
  protected array $vat_categories = [];

  /**
   * The order transition that issues. "place" is what the law expects.
   *
   * @var string
   */
  protected string $issue_on = 'place';

  /**
   * Whether the module issues on its own (checkout or payment, per gateway).
   *
   * Off when the site decides the moment itself and calls
   * OrderDocuments::issueFor(), as journal9 does.
   *
   * @var bool
   */
  protected bool $auto_issue = TRUE;

  /**
   * How long to wait on the API, in seconds.
   *
   * @var int
   */
  protected int $timeout = 30;

  /**
   * What every external reference of this site starts with.
   *
   * Empty: "drupal:<this business's machine name>:". Not derived from the
   * site's address, which differs between environments and would let a
   * staging copy and production name different documents alike.
   *
   * @var string
   */
  protected string $reference_prefix = '';

  /**
   * Which gateway pays with which AADE payment method.
   *
   * A list of ['gateway' => id, 'method' => code]. A gateway not listed is
   * suggested from its plugin: bank transfer (the manual plugin) 1, anything
   * else, an online card gateway, 7.
   *
   * @var array[]
   */
  protected array $payment_methods = [];

  /**
   * The payment method of an order that names no gateway. NULL: none sent.
   *
   * @var int|null
   */
  protected ?int $default_payment_method = NULL;

  /**
   * VAT and income classification per document type.
   *
   * A list of ['type', 'vat_category', 'vat_exemption_category',
   * 'income_classification_type', 'income_classification_category']; a type
   * not listed takes DEFAULT_DOCUMENT_SETTINGS.
   *
   * @var array[]
   */
  protected array $document_settings = [];

  /**
   * What each document type carries unless configured otherwise.
   *
   * Reproduces journal9's documents before the cutover: 24% (category 1) and
   * no exemption everywhere, classified per type as it did. A NULL VAT
   * category falls back to the tax rate map; a NULL classification category
   * to each line's goods or services.
   */
  public const DEFAULT_DOCUMENT_SETTINGS = [
    '11.2' => [
      'vat_category' => 1,
      'vat_exemption_category' => NULL,
      'income_classification_type' => 'E3_561_003',
      'income_classification_category' => 'category1_3',
    ],
    '2.1' => [
      'vat_category' => 1,
      'vat_exemption_category' => NULL,
      'income_classification_type' => 'E3_561_001',
      'income_classification_category' => 'category1_3',
    ],
    '2.2' => [
      'vat_category' => 1,
      'vat_exemption_category' => NULL,
      'income_classification_type' => 'E3_561_005',
      'income_classification_category' => 'category1_3',
    ],
    '2.3' => [
      'vat_category' => 1,
      'vat_exemption_category' => NULL,
      'income_classification_type' => 'E3_561_006',
      'income_classification_category' => 'category1_3',
    ],
    '1.1' => [
      'vat_category' => NULL,
      'vat_exemption_category' => NULL,
      'income_classification_type' => 'E3_561_001',
      'income_classification_category' => NULL,
    ],
    '1.2' => [
      'vat_category' => NULL,
      'vat_exemption_category' => NULL,
      'income_classification_type' => 'E3_561_005',
      'income_classification_category' => NULL,
    ],
    '1.3' => [
      'vat_category' => NULL,
      'vat_exemption_category' => NULL,
      'income_classification_type' => 'E3_561_006',
      'income_classification_category' => NULL,
    ],
    '11.1' => [
      'vat_category' => NULL,
      'vat_exemption_category' => NULL,
      'income_classification_type' => 'E3_561_003',
      'income_classification_category' => NULL,
    ],
  ];

  /**
   * AADE payment method: a payment account in Greece (bank transfer).
   */
  public const PAYMENT_DOMESTIC_ACCOUNT = 1;

  /**
   * AADE payment method: POS / e-POS (an online card gateway).
   */
  public const PAYMENT_POS = 7;

  /**
   * The instance URL, without a trailing slash.
   */
  public function getBaseUrl(): string {
    return rtrim($this->base_url, '/');
  }

  /**
   * The id of the key holding the token, never the token itself.
   */
  public function getKeyId(): string {
    return $this->key;
  }

  /**
   * The Commerce stores issuing through this business.
   *
   * @return string[]
   *   The result.
   */
  public function getStoreUuids(): array {
    return $this->stores;
  }

  /**
   * Whether this business issues for the given store.
   */
  public function servesStore(string $uuid): bool {
    return in_array($uuid, $this->stores, TRUE);
  }

  /**
   * The series to issue a document type under.
   *
   * Rows may name a series group (a journal, a conference: whatever the site
   * passes to issueFor()) and a gateway; the most specific row wins — group
   * and gateway, then group, then gateway, then the type alone.
   *
   * @param string $invoiceType
   *   The myDATA type.
   * @param string $group
   *   The series group, '' for none.
   * @param string $gateway
   *   The payment gateway id, '' for none.
   */
  public function seriesFor(string $invoiceType, string $group = '', string $gateway = ''): ?int {
    $best = NULL;
    $bestScore = -1;

    foreach ($this->series as $row) {
      $rowGroup = (string) ($row['group'] ?? '');
      $rowGateway = (string) ($row['gateway'] ?? '');

      if ($row['type'] !== $invoiceType
        || ($rowGroup !== '' && $rowGroup !== $group)
        || ($rowGateway !== '' && $rowGateway !== $gateway)) {
        continue;
      }

      $score = ($rowGroup !== '' ? 2 : 0) + ($rowGateway !== '' ? 1 : 0);

      if ($score > $bestScore) {
        $best = (int) $row['series_id'];
        $bestScore = $score;
      }
    }

    return $best;
  }

  /**
   * The rows that name neither a group nor a gateway, as a map.
   *
   * @return array
   *   Document type => series id.
   */
  public function getSeriesMap(): array {
    $map = [];

    foreach ($this->series as $row) {
      if (($row['group'] ?? '') === '' && ($row['gateway'] ?? '') === '') {
        $map[$row['type']] = (int) $row['series_id'];
      }
    }

    return $map;
  }

  /**
   * Replaces the rows that name neither a group nor a gateway.
   *
   * Rows for a group or a gateway are kept: they come from configuration the
   * site deploys, not from the settings form.
   *
   * @param array $map
   *   Document type => series id.
   */
  public function setSeriesMap(array $map): static {
    $rows = array_values(array_filter(
      $this->series,
      static fn (array $row): bool => ($row['group'] ?? '') !== '' || ($row['gateway'] ?? '') !== '',
    ));

    foreach ($map as $type => $seriesId) {
      if ((int) $seriesId > 0) {
        $rows[] = ['type' => (string) $type, 'series_id' => (int) $seriesId];
      }
    }

    $this->series = $rows;

    return $this;
  }

  /**
   * Every series row, including those for a group or a gateway.
   *
   * @return array[]
   *   Rows of type, series_id and optionally group and gateway.
   */
  public function getSeriesRows(): array {
    return $this->series;
  }

  /**
   * The tax-rate-to-VAT-category mapping, as a map.
   *
   * @return array
   *   Tax rate id => myDATA VAT category.
   */
  public function getVatCategories(): array {
    return array_column($this->vat_categories, 'vat_category', 'rate');
  }

  /**
   * Replaces the tax-rate-to-VAT-category mapping.
   *
   * @param array $map
   *   Tax rate id => myDATA VAT category.
   *
   * @return $this
   *   This instance.
   */
  public function setVatCategories(array $map): static {
    $rows = [];

    foreach ($map as $rate => $category) {
      if ((int) $category > 0) {
        $rows[] = ['rate' => (string) $rate, 'vat_category' => (int) $category];
      }
    }

    $this->vat_categories = $rows;

    return $this;
  }

  /**
   * The order transition that issues.
   */
  public function getIssueOn(): string {
    return $this->issue_on;
  }

  /**
   * How long to wait on the API, in seconds.
   */
  public function getTimeout(): int {
    return $this->timeout;
  }

  /**
   * Whether the module issues on its own at checkout or payment.
   */
  public function issuesAutomatically(): bool {
    return $this->auto_issue;
  }

  /**
   * The external references of this site.
   */
  public function references(): ExternalReference {
    return new ExternalReference($this->reference_prefix !== '' ? $this->reference_prefix : 'drupal:' . $this->id() . ':');
  }

  /**
   * The configured prefix, '' for the default.
   */
  public function getReferencePrefix(): string {
    return $this->reference_prefix;
  }

  /**
   * The AADE payment method of a gateway.
   *
   * @param string|null $gatewayId
   *   The gateway id, NULL when the order names none.
   * @param string|null $pluginId
   *   The gateway's plugin, for the suggestion when it is not mapped.
   *
   * @return int|null
   *   The payment method code, NULL to send none (the API then says cash).
   */
  public function paymentMethodFor(?string $gatewayId, ?string $pluginId = NULL): ?int {
    if ($gatewayId === NULL || $gatewayId === '') {
      return $this->default_payment_method;
    }

    foreach ($this->payment_methods as $row) {
      if ($row['gateway'] === $gatewayId && (int) $row['method'] > 0) {
        return (int) $row['method'];
      }
    }

    return self::suggestPaymentMethod($pluginId);
  }

  /**
   * The payment method a gateway plugin most likely means.
   *
   * Commerce's manual plugin is how a site takes bank transfers; anything
   * else that takes money on a site is a card or wallet gateway.
   */
  public static function suggestPaymentMethod(?string $pluginId): int {
    return $pluginId === 'manual' ? self::PAYMENT_DOMESTIC_ACCOUNT : self::PAYMENT_POS;
  }

  /**
   * The explicit gateway mapping.
   *
   * @return array
   *   Gateway id => payment method code.
   */
  public function getPaymentMethods(): array {
    return array_map('intval', array_column($this->payment_methods, 'method', 'gateway'));
  }

  /**
   * Replaces the gateway mapping.
   *
   * @param array $map
   *   Gateway id => payment method code; empty values are dropped.
   */
  public function setPaymentMethods(array $map): static {
    $rows = [];

    foreach ($map as $gateway => $method) {
      if ((int) $method > 0) {
        $rows[] = ['gateway' => (string) $gateway, 'method' => (int) $method];
      }
    }

    $this->payment_methods = $rows;

    return $this;
  }

  /**
   * The payment method of an order that names no gateway.
   */
  public function getDefaultPaymentMethod(): ?int {
    return $this->default_payment_method;
  }

  /**
   * VAT and classification for a document type.
   *
   * @return array
   *   vat_category, vat_exemption_category, income_classification_type and
   *   income_classification_category, each possibly NULL.
   */
  public function documentSettingsFor(string $type): array {
    $empty = [
      'vat_category' => NULL,
      'vat_exemption_category' => NULL,
      'income_classification_type' => NULL,
      'income_classification_category' => NULL,
    ];

    foreach ($this->document_settings as $row) {
      if ($row['type'] === $type) {
        return self::normaliseSettings($row) + $empty;
      }
    }

    return (self::DEFAULT_DOCUMENT_SETTINGS[$type] ?? []) + $empty;
  }

  /**
   * Replaces the per-type settings.
   *
   * @param array $map
   *   Document type => settings, as documentSettingsFor() returns them.
   */
  public function setDocumentSettings(array $map): static {
    $rows = [];

    foreach ($map as $type => $row) {
      $rows[] = ['type' => (string) $type] + self::normaliseSettings((array) $row);
    }

    $this->document_settings = $rows;

    return $this;
  }

  /**
   * What is wrong with one type's settings, as sentences. Empty: nothing.
   *
   * The instance refuses a line at 0% that does not say why (an exemption
   * category), and a line charging VAT that claims one. Both are caught here,
   * on the settings form and again before drafting, rather than by a refusal
   * after the order is placed.
   *
   * @return string[]
   *   The problems.
   */
  public static function documentSettingsProblems(string $type, array $settings): array {
    $settings = self::normaliseSettings($settings);
    $category = $settings['vat_category'];
    $exemption = $settings['vat_exemption_category'];
    $problems = [];

    if ($category === NULL) {
      if ($exemption !== NULL) {
        $problems[] = sprintf('%s: an exemption category needs the VAT category it explains.', $type);
      }
    }
    elseif (!array_key_exists($category, VatCategories::all()) || $category === VatCategories::WITHOUT_VAT) {
      $problems[] = sprintf('%s: VAT category %d is not one a sale can carry.', $type, $category);
    }
    elseif (VatCategories::rateOf($category) === 0.0 && $exemption === NULL) {
      $problems[] = sprintf('%s: VAT category %d charges no VAT, so it needs an exemption category saying why.', $type, $category);
    }
    elseif (VatCategories::rateOf($category) !== 0.0 && $exemption !== NULL) {
      $problems[] = sprintf('%s: VAT category %d charges VAT, so it cannot claim an exemption.', $type, $category);
    }

    if ($exemption !== NULL && ($exemption < 1 || $exemption > 31)) {
      $problems[] = sprintf('%s: exemption category %d does not exist (1-31).', $type, $exemption);
    }

    $classificationType = $settings['income_classification_type'];

    if ($classificationType !== NULL && preg_match('/^E3_\d+(_\d+)?$/', $classificationType) !== 1) {
      $problems[] = sprintf('%s: "%s" is not an income classification type (E3_...).', $type, $classificationType);
    }

    $classificationCategory = $settings['income_classification_category'];

    if ($classificationCategory !== NULL && preg_match('/^category\d+(_\d+)?$/', $classificationCategory) !== 1) {
      $problems[] = sprintf('%s: "%s" is not an income classification category (category1_...).', $type, $classificationCategory);
    }

    return $problems;
  }

  /**
   * One settings row, with empty strings read as NULL and numbers as ints.
   */
  protected static function normaliseSettings(array $row): array {
    $int = static fn ($v): ?int => $v === NULL || $v === '' ? NULL : (int) $v;
    $str = static fn ($v): ?string => $v === NULL || $v === '' ? NULL : (string) $v;

    return [
      'vat_category' => $int($row['vat_category'] ?? NULL),
      'vat_exemption_category' => $int($row['vat_exemption_category'] ?? NULL),
      'income_classification_type' => $str($row['income_classification_type'] ?? NULL),
      'income_classification_category' => $str($row['income_classification_category'] ?? NULL),
    ];
  }

}
