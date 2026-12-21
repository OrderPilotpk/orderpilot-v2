<?php

namespace App\Domain\Restaurant\MenuImageImport;

/** The answer stream broke after some items had arrived: the run keeps them as a partial result (no second, paid call). */
class MenuImageReadInterrupted extends \RuntimeException {}
