<?php

namespace App\Modules\Integrity;

/**
 * A new Integrity Check was requested while a cancelled one is still stopping.
 */
class IntegrityCheckStoppingException extends \RuntimeException
{
}
