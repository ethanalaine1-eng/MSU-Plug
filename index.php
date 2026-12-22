<?php
/**
 * Root entry point when the full project directory is uploaded directly to
 * Apache/InfinityFree `htdocs/` instead of pointing DocumentRoot at `public/`.
 */

declare(strict_types=1);

header('Location: public/index.php');
exit;
