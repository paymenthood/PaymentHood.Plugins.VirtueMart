<?php
/**
 * The address of one of the plugin's files with its version, for a stylesheet, a script or an image alike.
 *
 * A shop's caches (a CDN, a proxy, a tunnel) and its visitors' browsers keep a file for as long as its address stays
 * the same. The version is the file's own time, which an install or an update writes anew, so they take the new file
 * with the update that brings it, and a file under the same name with new content (a new logo) is never served stale.
 * The address is root-relative ('/joomla/media/...'), so it takes the page's scheme: Uri::root() gives http:// behind an
 * HTTPS proxy or tunnel, which the browser then blocks as mixed content.
 */

declare(strict_types=1);

namespace PaymentHood\Plugin\Payment\Paymenthood\Helper;

use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

final class AssetVersion
{
    /** $path: the file's path from the site's root, as in its address. */
    public static function url(string $path): string
    {
        $file = JPATH_ROOT . '/' . $path;
        $time = is_file($file) ? filemtime($file) : false;

        return Uri::root(true) . '/' . $path . ($time === false ? '' : '?v=' . $time);
    }
}
