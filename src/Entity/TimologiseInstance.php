<?php

declare(strict_types=1);

namespace Drupal\timologise\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\timologise\Form\TimologiseInstanceDeleteForm;
use Drupal\timologise\Form\TimologiseInstanceForm;
use Drupal\timologise\TimologiseInstanceListBuilder;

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
    'classifications',
    'issue_on',
    'timeout',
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
   * Fallback income classification, as ['type' => …, 'category' => …].
   *
   * @var array
   */
  protected array $classifications = [];

  /**
   * The order transition that issues. 'place' is what the law expects.
   */
  /**
   * The order transition that issues. "place" is what the law expects.
   *
   * @var string
   */
  protected string $issue_on = 'place';

  /**
   * How long to wait on the API, in seconds.
   *
   * @var int
   */
  protected int $timeout = 30;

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
   * The series to issue a given document type under.
   */
  public function seriesFor(string $invoiceType): ?int {
    foreach ($this->series as $row) {
      if ($row['type'] === $invoiceType) {
        return (int) $row['series_id'];
      }
    }

    return NULL;
  }

  /**
   * The mapping as a map, for callers reading it rather than storing it.
   *
   * @return array
   *   Document type => series id.
   */
  public function getSeriesMap(): array {
    return array_column($this->series, 'series_id', 'type');
  }

  /**
   * Replaces the type-to-series mapping.
   *
   * @param array $map
   *   Document type => series id.
   */
  public function setSeriesMap(array $map): static {
    $rows = [];

    foreach ($map as $type => $seriesId) {
      if ((int) $seriesId > 0) {
        $rows[] = ['type' => (string) $type, 'series_id' => (int) $seriesId];
      }
    }

    $this->series = $rows;

    return $this;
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
   * The fallback income classification.
   *
   * @return array
   *   The classification, as type and category.
   */
  public function getClassifications(): array {
    return $this->classifications;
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

}
