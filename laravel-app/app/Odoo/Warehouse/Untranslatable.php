<?php
declare(strict_types=1);

namespace App\Odoo\Warehouse;

/**
 * A query the warehouse cannot answer exactly the way Odoo would. The
 * warehouse client catches it and sends the call to live Odoo instead.
 */
final class Untranslatable extends \RuntimeException
{
}
