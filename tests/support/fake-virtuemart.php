<?php
// Stand-ins for the parts of Joomla and VirtueMart that the plugin's pay step, its buyer's pages and its webhook touch,
// for the plain-PHP checks in tests/webhook-order-check.php: Joomla's application (the site's secret, messages, the
// response status, the redirect), the database (the plugin's row of #__extensions, where its connection is kept),
// VirtueMart's request, orders, payment methods, cart and plugin table, the HTTP client, the log, and a webhook's
// headers and body. No Joomla, no VirtueMart, no database server and no network.
//
// They do what the real ones do only as far as the plugin uses them. handlePaymentUserCancel is VirtueMart 4.4's: it
// puts the order back to Pending. What VirtueMart's controller and Joomla do around the plugin's events is not
// checked by them.

namespace PaymenthoodChecks {

    // For the command-line checks alone: these classes carry Joomla's and VirtueMart's names and must never meet the
    // real ones.
    if (PHP_SAPI !== 'cli') {
        exit;
    }

    /** Everything the stand-ins read and record during one check. */
    final class World
    {
        public const SITE_SECRET  = 'a0f1e2d3c4b5a69788796a5b4c3d2e1f';
        public const METHOD_ID    = 3;
        public const OTHER_METHOD = 4;

        public const LIVE_APP               = 'liveapp';
        public const LIVE_KEY               = 'live.api.key';
        public const LIVE_WEBHOOK_TOKEN     = '1111111111111111111111111111111111111111111111111111111111111111';
        public const LIVE_SIGNING_SECRET    = 'whsec_bGl2ZS1zaWduaW5nLXNlY3JldC1vZi10aGUtY2hlY2s=';
        public const SANDBOX_APP            = 'sandboxapp';
        public const SANDBOX_KEY            = 'sandbox.api.key';
        public const SANDBOX_WEBHOOK_TOKEN  = '2222222222222222222222222222222222222222222222222222222222222222';
        public const SANDBOX_SIGNING_SECRET = 'whsec_c2FuZGJveC1zaWduaW5nLXNlY3JldC1vZi10aGUtY2hlY2s=';

        public static string $siteSecret = self::SITE_SECRET;

        /** The request's parameters, as vRequest reads them. */
        public static array $query = [];

        /** Whether the visitor is one of the shop's managers, whom vmError shows its first text. */
        public static bool $manager = false;

        /** What getallheaders() returns. */
        public static array $allHeaders = [];

        /** What php://input holds while a webhook runs. */
        public static string $body = '';

        /** The plugin's row of #__extensions. */
        public static ?\stdClass $row = null;

        /** @var array<int, \stdClass> VirtueMart's orders, by id */
        public static array $orders = [];

        /** @var array<int, \stdClass> VirtueMart's payment methods, by id */
        public static array $methods = [];

        /** @var array<string, string> The plugin's language strings, from its en-GB file */
        public static array $texts = [];

        public static array $messages = [];
        public static array $headers = [];
        public static ?string $redirect = null;
        public static array $logs = [];

        /** Every log line of all the checks so far: reset() keeps them. */
        public static array $allLogs = [];

        /** Every call the plugin made to Paymenthood. */
        public static array $httpCalls = [];

        /** @var callable|null fn(string $method, string $url, ?string $body): array{0: int, 1: string} */
        public static $http = null;

        /** Every read of an order or of its number, by what read it. */
        public static array $orderReads = [];

        /** Every status VirtueMart was asked to give an order: [order id, status, comments]. */
        public static array $statusUpdates = [];

        /** Every row the plugin stored in its table. */
        public static array $pluginWrites = [];

        /** Every order handlePaymentUserCancel was called for. */
        public static array $userCancels = [];

        public static bool $cartEmptied = false;
        public static bool $cartSaved = false;

        /** A shop connected to a project, in sandbox mode, with no order yet. */
        public static function reset(): void
        {
            self::$siteSecret = self::SITE_SECRET;
            self::$row        = (object) [
                'extension_id' => 42,
                'params'       => '{"sandbox":"1"}',
                'custom_data'  => json_encode(self::connection()),
            ];
            self::$orders     = [];
            self::$methods    = [
                self::METHOD_ID    => self::method(),
                self::OTHER_METHOD => (object) ['virtuemart_paymentmethod_id' => self::OTHER_METHOD, 'payment_element' => 'standard'],
            ];
            self::$texts      = parse_ini_file(__DIR__ . '/../../language/en-GB/plg_vmpayment_paymenthood.ini', false, INI_SCANNER_RAW) ?: [];
            self::$http       = null;

            self::request();
        }

        /** The next request: what the plugin did and was asked starts over, the shop's data stays. */
        public static function request(array $query = []): void
        {
            self::$query         = $query;
            self::$manager       = false;
            self::$allHeaders    = [];
            self::$body          = '';
            self::$messages      = [];
            self::$headers       = [];
            self::$redirect      = null;
            self::$logs          = [];
            self::$httpCalls     = [];
            self::$orderReads    = [];
            self::$statusUpdates = [];
            self::$pluginWrites  = [];
            self::$userCancels   = [];
            self::$cartEmptied   = false;
            self::$cartSaved     = false;

            foreach (array_keys($_SERVER) as $name) {
                if (strpos($name, 'HTTP_') === 0 || strpos($name, 'REDIRECT_HTTP_') === 0) {
                    unset($_SERVER[$name]);
                }
            }

            http_response_code(200);
        }

        /** The connection as ConnectionStore keeps it, its signing secrets left out where $signed is false. */
        public static function connection(bool $signed = true): array
        {
            return [
                'project_id'                     => '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6',
                'project_name'                   => 'Check shop',
                'live_app_id'                    => self::LIVE_APP,
                'live_token'                     => self::LIVE_KEY,
                'live_webhook_secret'            => self::LIVE_WEBHOOK_TOKEN,
                'live_webhook_signing_secret'    => $signed ? self::LIVE_SIGNING_SECRET : '',
                'sandbox_app_id'                 => self::SANDBOX_APP,
                'sandbox_token'                  => self::SANDBOX_KEY,
                'sandbox_webhook_secret'         => self::SANDBOX_WEBHOOK_TOKEN,
                'sandbox_webhook_signing_secret' => $signed ? self::SANDBOX_SIGNING_SECRET : '',
            ];
        }

        /** The shop's Paymenthood payment method, with VirtueMart's default statuses. */
        public static function method(array $statuses = []): \stdClass
        {
            return (object) ($statuses + [
                'virtuemart_paymentmethod_id' => self::METHOD_ID,
                'virtuemart_vendor_id'        => 1,
                'payment_element'             => 'paymenthood',
                'payment_name'                => 'Paymenthood',
                'payment_desc'                => '',
                'payment_currency'            => 47,
                'email_currency'              => 'vendor',
                'cost_per_transaction'        => 0,
                'cost_min_transaction'        => 0,
                'cost_percent_total'          => 0,
                'tax_id'                      => 0,
                'status_pending'              => 'P',
                'status_success'              => 'C',
                'status_failed'               => 'X',
                'status_refunded'             => 'R',
                'status_cancelled'            => 'X',
            ]);
        }

        /** An order of the shop's Paymenthood method. */
        public static function addOrder(int $id, string $number, string $pass, string $status = 'P', float $total = 12.5): void
        {
            self::$orders[$id] = (object) [
                'virtuemart_order_id'         => $id,
                'virtuemart_user_id'          => 0,
                'virtuemart_paymentmethod_id' => self::METHOD_ID,
                'order_number'                => $number,
                'order_pass'                  => $pass,
                'order_status'                => $status,
                'order_total'                 => $total,
                'order_tax'                   => 0,
                'order_shipment'              => 0,
                'order_discount'              => 0,
                'order_currency'              => 47,
                'user_currency_id'            => 47,
                'payment_currency_id'         => 47,
            ];
        }

        /** VirtueMart's getOrder() of an order: its details, the bill-to one being the order with its address. */
        public static function orderArray(int $id): array
        {
            $orderBT = clone self::$orders[$id];

            return ['details' => ['BT' => $orderBT, 'ST' => clone $orderBT], 'items' => [], 'history' => [], 'calc_rules' => []];
        }

        /** Run $run with php://input holding $body, as a webhook's request has it. */
        public static function withBody(string $body, callable $run)
        {
            self::$body = $body;
            stream_wrapper_unregister('php');
            stream_wrapper_register('php', PhpInput::class);

            try {
                return $run();
            } finally {
                stream_wrapper_restore('php');
            }
        }

        public static function text(string $key): string
        {
            return self::$texts[$key] ?? $key;
        }

        public static function log(string $line): void
        {
            self::$logs[]    = $line;
            self::$allLogs[] = $line;
        }
    }

    /** php://input of a webhook's request; any other php:// stream does not open while it stands in. */
    final class PhpInput
    {
        public $context;
        private int $position = 0;

        public function stream_open($path, $mode, $options, &$openedPath): bool
        {
            return $path === 'php://input';
        }

        public function stream_read($count)
        {
            $chunk           = (string) substr(World::$body, $this->position, $count);
            $this->position += strlen($chunk);

            return $chunk;
        }

        public function stream_eof(): bool
        {
            return $this->position >= strlen(World::$body);
        }

        public function stream_stat(): array
        {
            return ['size' => strlen(World::$body)];
        }
    }

    final class FakeApplication
    {
        public function get($name, $default = null)
        {
            return $name === 'secret' ? World::$siteSecret : $default;
        }

        public function enqueueMessage($message, $type = 'message'): void
        {
            World::$messages[] = ['type' => $type, 'message' => (string) $message];
        }

        public function setHeader($name, $value, $replace = false)
        {
            World::$headers[strtolower((string) $name)] = (string) $value;

            return $this;
        }

        /** Joomla's redirect ends the request; the plugin's own code after it is not reached there either. */
        public function redirect($url, $status = 303): void
        {
            World::$redirect = (string) $url;
        }
    }

    final class FakeQuery
    {
        public string $type = '';
        public array $columns = [];
        public string $table = '';
        public array $wheres = [];

        public function select($columns): self
        {
            $this->type    = 'select';
            $this->columns = array_merge($this->columns, (array) $columns);

            return $this;
        }

        public function from($table): self
        {
            $this->table = (string) $table;

            return $this;
        }

        public function update($table): self
        {
            $this->type  = 'update';
            $this->table = (string) $table;

            return $this;
        }

        public function set($set): self
        {
            return $this;
        }

        public function where($where): self
        {
            $this->wheres[] = (string) $where;

            return $this;
        }
    }

    /**
     * The plugin's row of #__extensions, and the order query of the pay step (loadVmOrder). These checks never write:
     * a write fails them.
     */
    final class FakeDatabase
    {
        /** @var FakeQuery|string|null */
        private $query = null;

        public function getQuery($new = false): FakeQuery
        {
            return new FakeQuery();
        }

        public function quoteName($name)
        {
            return is_array($name) ? array_map([$this, 'quoteName'], $name) : '`' . $name . '`';
        }

        public function quote($text): string
        {
            return "'" . str_replace("'", "''", (string) $text) . "'";
        }

        public function setQuery($query): self
        {
            $this->query = $query;

            return $this;
        }

        public function loadAssoc(): ?array
        {
            $query = $this->query;

            if (!$query instanceof FakeQuery || !$this->isForThePluginRow($query)) {
                return null;
            }

            $row = [];
            foreach ($query->columns as $column) {
                $name       = trim($column, '`');
                $row[$name] = World::$row->$name ?? null;
            }

            return $row;
        }

        public function loadResult()
        {
            $row = $this->loadAssoc();

            return $row === null ? null : (array_values($row)[0] ?? null);
        }

        /** loadVmOrder()'s query: the order with its bill-to address, country and currency. */
        public function loadObject()
        {
            $query = $this->query;

            if (!is_string($query) || preg_match('/`virtuemart_order_id` = (\d+)/', $query, $match) !== 1) {
                return null;
            }

            World::$orderReads[] = 'loadVmOrder';
            $order = World::$orders[(int) $match[1]] ?? null;

            return $order === null ? null : (object) ((array) $order + [
                'first_name'    => 'Ada',
                'last_name'     => 'Buyer',
                'email'         => 'ada@example.com',
                'phone_1'       => '',
                'address_1'     => '1 Check Street',
                'zip'           => '1000',
                'city'          => 'Checktown',
                'country_code'  => 'NL',
                'country_name'  => 'Netherlands',
                'currency_code' => 'EUR',
            ]);
        }

        public function execute(): bool
        {
            throw new \LogicException('A check wrote to the database: ' . print_r($this->query, true));
        }

        private function isForThePluginRow(FakeQuery $query): bool
        {
            $where = implode(' AND ', $query->wheres);

            return World::$row !== null && $query->table === '`#__extensions`'
                && strpos($where, "`element` = 'paymenthood'") !== false
                && strpos($where, "`type` = 'plugin'") !== false
                && strpos($where, "`folder` = 'vmpayment'") !== false;
        }
    }

    final class FakeHttp
    {
        public function get($url, $headers = [], $timeout = null)
        {
            return $this->call('GET', $url, null);
        }

        public function post($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('POST', $url, $data);
        }

        public function patch($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('PATCH', $url, $data);
        }

        private function call(string $method, string $url, $body)
        {
            World::$httpCalls[] = ['method' => $method, 'url' => $url, 'body' => $body];

            if (World::$http === null) {
                throw new \RuntimeException('There is no network in the checks.');
            }

            [$code, $answer] = (World::$http)($method, $url, $body);

            return (object) ['code' => $code, 'body' => $answer, 'headers' => []];
        }
    }

    final class FakeVendorModel
    {
        public function getVendor($id = null)
        {
            return (object) ['vendor_currency' => 47];
        }

        public function getVendorAndAcceptedCurrencies($id)
        {
            return ['vendor_currency' => 47, 'all_currencies' => '47'];
        }
    }
}

namespace Joomla\CMS {

    use PaymenthoodChecks\FakeApplication;
    use PaymenthoodChecks\FakeDatabase;

    class Factory
    {
        public static function getApplication()
        {
            return new FakeApplication();
        }

        public static function getDbo()
        {
            return new FakeDatabase();
        }
    }
}

namespace Joomla\CMS\Uri {

    class Uri
    {
        public static function root($pathonly = false, $path = null)
        {
            return $pathonly ? '' : 'https://shop.example/';
        }
    }
}

namespace Joomla\CMS\Log {

    use PaymenthoodChecks\World;

    class Log
    {
        public const ALL     = 30719;
        public const ERROR   = 8;
        public const WARNING = 16;
        public const INFO    = 64;
        public const DEBUG   = 128;

        public static function addLogger(...$arguments): void
        {
        }

        public static function add($entry, $priority = self::INFO, $category = '', $date = null, array $context = []): void
        {
            World::log((string) $entry);
        }
    }
}

namespace Joomla\CMS\Http {

    class HttpFactory
    {
        public static function getHttp(...$arguments)
        {
            return new \PaymenthoodChecks\FakeHttp();
        }
    }
}

namespace {

    use PaymenthoodChecks\World;

    define('JPATH_ADMINISTRATOR', '/nonexistent/administrator');
    define('JPATH_PLUGINS', '/nonexistent/plugins');
    define('JPATH_ROOT', '/nonexistent');

    // What getallheaders() returns on a web server: here what the check put there. (PHP's command line has none.)
    if (!function_exists('getallheaders')) {
        function getallheaders(): array
        {
            return World::$allHeaders;
        }
    }

    function vmInfo($publicdescr, $value = null)
    {
        World::$messages[] = ['type' => 'info', 'message' => vmText::_($publicdescr)];

        return $publicdescr;
    }

    function vmWarn($publicdescr, $value = null)
    {
        World::$messages[] = ['type' => 'warning', 'message' => vmText::_($publicdescr)];

        return $publicdescr;
    }

    /** As VirtueMart 3 and 4 have it: a shop manager is shown the first text, anybody else the public one, if any. */
    function vmError($descr, $publicdescr = '', $trace = 4, $debugvalues = null)
    {
        if (World::$manager) {
            World::$messages[] = ['type' => 'error', 'message' => 'vmError: ' . vmText::_($descr)];
        } elseif (!empty($publicdescr)) {
            World::$messages[] = ['type' => 'error', 'message' => vmText::_($publicdescr)];
        }
    }

    class vmText
    {
        public static function _($key)
        {
            return World::text((string) $key);
        }
    }

    class vmLanguage
    {
        public static function loadJLang(...$arguments): bool
        {
            return true;
        }
    }

    /** VirtueMart's request: getInt and getString filter as vRequest does, a value in parts stays in parts. */
    class vRequest
    {
        public static function getInt($name, $default = 0)
        {
            if (!array_key_exists($name, World::$query)) {
                return $default;
            }

            $value = World::$query[$name];

            return is_array($value)
                ? array_map(static function ($item) { return filter_var($item, FILTER_SANITIZE_NUMBER_INT); }, $value)
                : filter_var($value, FILTER_SANITIZE_NUMBER_INT);
        }

        public static function getString($name, $default = '')
        {
            if (!array_key_exists($name, World::$query)) {
                return $default;
            }

            $value = World::$query[$name];

            return is_array($value) ? $value : strip_tags(trim((string) $value));
        }
    }

    class VmModel
    {
        public static function getModel($name)
        {
            return $name === 'vendor' ? new PaymenthoodChecks\FakeVendorModel() : new VirtueMartModelOrders();
        }
    }

    class VirtueMartModelOrders
    {
        public static function getOrderIdByOrderNumber($orderNumber)
        {
            World::$orderReads[] = 'getOrderIdByOrderNumber';

            foreach (World::$orders as $id => $order) {
                if ($order->order_number === $orderNumber) {
                    return (string) $id;
                }
            }

            return null;
        }

        public function getOrder($virtuemart_order_id)
        {
            World::$orderReads[] = 'getOrder';

            return World::orderArray((int) $virtuemart_order_id);
        }

        public function getOrderNumber($virtuemart_order_id)
        {
            World::$orderReads[] = 'getOrderNumber';

            return World::$orders[(int) $virtuemart_order_id]->order_number ?? null;
        }

        public function updateStatusForOneOrder($virtuemart_order_id, $inputOrder, $useTriggers = true)
        {
            $inputOrder = (array) $inputOrder;

            World::$statusUpdates[] = [(int) $virtuemart_order_id, $inputOrder['order_status'], $inputOrder['comments'] ?? ''];
            World::$orders[(int) $virtuemart_order_id]->order_status = $inputOrder['order_status'];

            return true;
        }
    }

    class VirtueMartCart
    {
        public $_confirmDone = true;
        public $_dataValidated = true;

        public static function getCart()
        {
            return new self();
        }

        public function emptyCart(): void
        {
            World::$cartEmptied = true;
        }

        public function setCartIntoSession(): void
        {
            World::$cartSaved = true;
        }
    }

    class shopFunctions
    {
        public static function getCurrencyByID($id, $fld = 'currency_name')
        {
            return 'EUR';
        }
    }

    /** VirtueMart's base of a payment plugin, as far as the plugin's pay step, buyer's pages and webhook use it. */
    class vmPSPlugin
    {
        public $_name = 'paymenthood';
        public $_currentMethod = null;
        public $_loggable = false;
        public $tableFields = [];
        public $_jid = 0;
        protected $_tablepkey = 'id';
        protected $_tableId = 'id';
        protected $_configTableFieldName = 'payment_params';

        public function __construct(&$subject, $config)
        {
        }

        public function getVarsToPush()
        {
            return [];
        }

        public function addVarsToPushCore(&$varsToPush, $type = 0)
        {
        }

        public function setConfigParameterable($paramsFieldName, $varsToPush)
        {
        }

        public function getVmPluginMethod($int, $cache = true)
        {
            $method = World::$methods[(int) $int] ?? null;

            return $method === null ? false : clone $method;
        }

        public function selectedThisElement($element)
        {
            return $this->_name === $element;
        }

        public function selectedThisByMethodId($id = 'type')
        {
            $method = World::$methods[(int) $id] ?? null;

            return $method !== null && $method->payment_element === $this->_name;
        }

        protected function storePSPluginInternalData($values, $primaryKey = 0, $preload = false)
        {
            World::$pluginWrites[] = $values;

            return $values;
        }

        protected function renderPluginName($plugin)
        {
            return (string) ($plugin->payment_name ?? '');
        }

        /** VirtueMart 4.4's, the call noted: the order back to Pending, with VirtueMart's comment. It removes no order. */
        function handlePaymentUserCancel($virtuemart_order_id)
        {
            if ($virtuemart_order_id) {
                World::$userCancels[] = (int) $virtuemart_order_id;

                $modelOrder = VmModel::getModel('orders');
                $order['order_status']        = 'P';
                $order['virtuemart_order_id'] = $virtuemart_order_id;
                $order['customer_notified']   = 0;
                $order['comments']            = vmText::_('COM_VIRTUEMART_PAYMENT_CANCELLED_BY_SHOPPER') . ' ' . $this->_name;
                $modelOrder->updateStatusForOneOrder($virtuemart_order_id, $order, true);
            }
        }

        static function getAmountInCurrency($amount, $currencyId)
        {
            return ['value' => round((float) $amount, 2), 'display' => number_format((float) $amount, 2)];
        }
    }
}
