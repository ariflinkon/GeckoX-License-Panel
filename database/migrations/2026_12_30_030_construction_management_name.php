<?php

/**
 * GeckoX Site Log is sold as Construction Management now. Only the name and the text change; the code (geckox-sitelog), the key prefix and
 * every license stay. A name that an administrator chose is kept. Safe to re-run.
 */
declare(strict_types=1);

use GeckoX\Db;
use GeckoX\Util;

return static function (): void {
    Db::q("UPDATE products SET name = ?, updated_at = ? WHERE code = 'geckox-sitelog' AND name = 'GeckoX Site Log'", ['Construction Management', Util::now()]);
};
