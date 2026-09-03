<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

/**
 * The myDATA document types this module issues.
 *
 * Named rather than written as literals throughout, because a document type is
 * the one decision here that cannot be corrected afterwards: a transmitted
 * document is immutable at AADE, and issuing under the wrong type can only be
 * credited, never amended.
 */
final class DocumentType {

  public const SALES_INVOICE = '1.1';
  public const SALES_INTRA_COMMUNITY = '1.2';
  public const SALES_THIRD_COUNTRY = '1.3';

  public const SERVICE_INVOICE = '2.1';
  public const SERVICE_INTRA_COMMUNITY = '2.2';
  public const SERVICE_THIRD_COUNTRY = '2.3';

  public const RETAIL_RECEIPT = '11.1';
  public const RETAIL_SERVICE_RECEIPT = '11.2';

  public const CREDIT_NOTE = '5.1';
  public const RETAIL_CREDIT_NOTE = '11.4';

  /**
   * Every type this module can resolve to, for a settings form to map.
   *
   * @return string[]
   *   The document types.
   */
  public static function all(): array {
    return [
      self::SALES_INVOICE,
      self::SERVICE_INVOICE,
      self::SALES_INTRA_COMMUNITY,
      self::SERVICE_INTRA_COMMUNITY,
      self::SALES_THIRD_COUNTRY,
      self::SERVICE_THIRD_COUNTRY,
      self::RETAIL_RECEIPT,
      self::RETAIL_SERVICE_RECEIPT,
      self::CREDIT_NOTE,
      self::RETAIL_CREDIT_NOTE,
    ];
  }

  /**
   * The credit note that answers a given document.
   *
   * A retail receipt is credited by a retail credit note; everything else by an
   * ordinary one. Refunds are never corrections — a transmitted document cannot
   * be amended.
   *
   * @param string $type
   *   The type of the document being credited.
   *
   * @return string
   *   The credit note type to issue.
   */
  public static function creditNoteFor(string $type): string {
    return str_starts_with($type, '11.')
      ? self::RETAIL_CREDIT_NOTE
      : self::CREDIT_NOTE;
  }

}
