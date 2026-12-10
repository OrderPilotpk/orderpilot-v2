<?php

namespace App\Domain\CommercialBilling;

/** The commercial model of a restaurant (or order) cannot be decided from the stored records. Always fails closed. */
class CommercialModelUnresolvableException extends CommercialAccountingException {}
