<?php

namespace App\Domain\CommercialBilling\Notifications;

/**
 * The wallet ledger rows of one restaurant cannot be put into a single trustworthy chronological order (same-second rows whose
 * balance chain does not identify the order, or a ledger that does not reconcile with the wallet). Wallet notices FAIL CLOSED:
 * nothing is recorded for that restaurant and the condition is reported (processor stats + log), never guessed.
 */
final class LedgerOrderUnresolved extends \RuntimeException {}
