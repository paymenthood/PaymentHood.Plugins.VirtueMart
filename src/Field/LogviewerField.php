<?php
/**
 * PaymentHood Log Viewer Field
 * Renders: log file path with monospace styling
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Field;

defined('_JEXEC') or die;

use Joomla\CMS\Form\FormField;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentHelper;

class LogviewerField extends FormField
{
    protected $type = 'Logviewer';

    public function getInput(): string
    {
        // Joomla's own log folder, in a file Joomla guards with a die() line (see PaymentHelper::LOG_FILE).
        $logFile = PaymentHelper::logFilePath();
        $exists  = is_file($logFile);

        $pathEsc = htmlspecialchars($logFile, ENT_QUOTES, 'UTF-8');

        if ($exists) {
            $size    = filesize($logFile);
            $sizeStr = $size < 1024
                ? $size . ' B'
                : round($size / 1024, 1) . ' KB';
            $info = ' <span class="badge bg-secondary">' . htmlspecialchars($sizeStr, ENT_QUOTES, 'UTF-8') . '</span>';
        } else {
            $info = ' <span class="text-muted">(not yet created)</span>';
        }

        $html = '<p class="ph-log-path">' . $pathEsc . $info . '</p>';

        // The plain-text log of versions up to 2.0.13 is deleted wherever the plugin logs. Should the
        // server refuse to delete it, the admin is told: the web server may serve that file.
        if (!PaymentHelper::removeLegacyLogFile()) {
            $legacyEsc = htmlspecialchars(JPATH_ADMINISTRATOR . PaymentHelper::LEGACY_LOG_FILE, ENT_QUOTES, 'UTF-8');
            $html .= '<div class="alert alert-warning mt-2" role="alert">'
                . 'An old log file of this plugin could not be removed. Please delete it by hand: '
                . '<span class="ph-log-path">' . $legacyEsc . '</span></div>';
        }

        return $html;
    }
}
