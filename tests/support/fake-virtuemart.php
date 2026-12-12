<?php
// Stand-ins for the parts of Joomla and VirtueMart that the plugin's pay step, its return page, its events, its connect and
// its settings touch, for the plain-PHP checks in tests/webhook-order-check.php and tests/connect-check.php: Joomla's
// application (the site's secret, messages, the response status, the redirect, the administrator's user, request, session
// and document), the database (the plugin's row of #__extensions, where its connection is kept), VirtueMart's request,
// orders, payment methods, cart and plugin table, the HTTP client, the log, and an event's headers and body. No Joomla, no
// VirtueMart, no database server and no network.
//
// They do what the real ones do only as far as the plugin uses them. What VirtueMart's controller and Joomla do around the
// plugin's events is not checked by them.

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
        public const SITE_ROOT    = 'https://shop.example/';
        public const METHOD_ID    = 3;
        public const OTHER_METHOD = 4;

        public const PROJECT_ID             = '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6';
        public const LIVE_APP               = 'liveapp';
        public const LIVE_KEY               = 'ph_live_Lk7Qm2Xv9Rt4Wz8Bn3Cd6Fg1Hj5';
        public const LIVE_SHOP              = '0b8e2c1d-7f6a-4e5b-9c3d-2a1b0c9d8e7f';
        public const LIVE_WEBHOOK_TOKEN     = '1111111111111111111111111111111111111111111111111111111111111111';
        public const LIVE_SIGNING_SECRET    = 'whsec_bGl2ZS1zaWduaW5nLXNlY3JldC1vZi10aGUtY2hlY2s=';
        public const SANDBOX_APP            = 'sandboxapp';
        public const SANDBOX_KEY            = 'ph_sandbox_Sb4Kp8Wq2Ze6Ry1Tu9Io3Pa7Sd5';
        public const SANDBOX_SHOP           = '9a7b6c5d-4e3f-4a2b-8c1d-0e9f8a7b6c5d';
        public const SANDBOX_WEBHOOK_TOKEN  = '2222222222222222222222222222222222222222222222222222222222222222';
        public const SANDBOX_SIGNING_SECRET = 'whsec_c2FuZGJveC1zaWduaW5nLXNlY3JldC1vZi10aGUtY2hlY2s=';

        /** Tokens of the API the plugin used before 2.2.0, as a connect before 2.2.0 stored them. */
        public const LIVE_OLD_TOKEN    = 'live.old.token';
        public const SANDBOX_OLD_TOKEN = 'sandbox.old.token';

        public static string $siteSecret = self::SITE_SECRET;

        /** What Uri::root() answers: the site's own idea of its address. */
        public static string $siteRoot = self::SITE_ROOT;

        /** The request's parameters, as vRequest reads them and as Joomla's input's GET has them. */
        public static array $query = [];

        /** The request's POST parameters, as Joomla's input has them. */
        public static array $post = [];

        public static string $requestMethod = 'GET';

        /** Whether the request carries Joomla's form token. */
        public static bool $formTokenValid = false;

        /** The Joomla application the request runs in: 'site' or 'administrator'. */
        public static string $client = 'site';

        /** The logged-in user (id, guest), or null. */
        public static ?\stdClass $user = null;

        /** Whether the user may manage and edit plugins. */
        public static bool $userMayEditPlugins = false;

        /** The user's session. */
        public static array $session = [];

        /** Whether the database takes writes (the connect's); without it a write fails the check. */
        public static bool $databaseWritable = false;

        /** Whether the visitor is one of the shop's managers, whom vmError shows its first text. */
        public static bool $manager = false;

        /** What getallheaders() returns. */
        public static array $allHeaders = [];

        /** What php://input holds while an event runs. */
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
        /** The priority of each of $allLogs' lines, at its index. */
        public static array $allLevels = [];

        /** Every call the plugin made to Paymenthood: method, url, body, headers, timeout, options, adapters, transport. */
        public static array $httpCalls = [];

        /**
         * @var callable|null fn(string $method, string $url, ?string $body, array $headers): array{0: int, 1: string, 2?: array}
         * The third, where given, is the answer's headers: a 3xx with a Location is followed as Joomla's transport would.
         */
        public static $http = null;

        /**
         * Joomla's transports the server has, in the order Joomla tries them where a call names none: the socket transport
         * first here, so a call that does not restrict its transports gets the one that follows any redirect.
         */
        public static array $transports = ['socket', 'curl', 'stream'];

        /** Every read of an order or of its number, by what read it. */
        public static array $orderReads = [];

        /** Every status VirtueMart was asked to give an order: [order id, status, comments]. */
        public static array $statusUpdates = [];

        /**
         * @var array<int, array{order: int, comments: string}> VirtueMart's order histories, by the entry's id: they last
         * across requests
         */
        public static array $histories = [];

        /** Whether VirtueMart loses a history entry while it says the status was written (its own errors are swallowed). */
        public static bool $failHistoryWrites = false;

        /** Whether VirtueMart writes a history entry without its comment. */
        public static bool $loseHistoryComments = false;

        /** The payment method the lock of an order's row reads, where it changed after the order was read: null for none. */
        public static ?int $lockedMethod = null;

        /** The plugin table's columns as the database has them (the update script's, and the checkout's), null for no table. */
        public static ?array $tableColumns = null;

        /** The plugin table's columns of this version. */
        public const TABLE_COLUMNS = ['id' => 'int unsigned', 'virtuemart_order_id' => 'int unsigned', 'order_number' => 'char(64)',
            'virtuemart_paymentmethod_id' => 'mediumint unsigned', 'payment_name' => 'varchar(5000)', 'payment_order_total' => 'decimal(15,5)',
            'payment_currency' => 'char(3)', 'email_currency' => 'char(3)', 'cost_per_transaction' => 'decimal(10,2)',
            'cost_min_transaction' => 'decimal(10,2)', 'cost_percent_total' => 'decimal(10,2)', 'tax_id' => 'smallint',
            'paymenthood_payment_id' => 'varchar(64)', 'paymenthood_app_id' => 'varchar(64)', 'paymenthood_transaction_id' => 'varchar(128)',
            'paymenthood_payment_state' => 'varchar(32)', 'paymenthood_revision' => 'varchar(32)', 'paymenthood_notes' => 'varchar(255)',
            'paymenthood_cart_emptied' => 'varchar(32)', 'paymenthood_fullresponse' => 'text'];

        /** Every statement that changed a table's columns. */
        public static array $alters = [];

        /** Each read of the plugin's row of #__extensions (its connection) in this request. */
        public static int $connectionReads = 0;

        /** How many writes of the plugin's row of #__extensions succeed before the next ones fail: null for no limit. */
        public static ?int $writesBeforeFailure = null;

        /** The rows the database's last update changed. */
        public static int $affectedRows = 0;

        /** Every row the plugin stored in its table, and every update of one: what it wrote. */
        public static array $pluginWrites = [];

        /** @var array<int, array> The plugin table's rows, by their id: they last across requests, as a table's do */
        public static array $pluginRows = [];

        /** Every lock of an order's row (SELECT ... FOR UPDATE), by the order's id, and the transactions around them. */
        public static array $locks = [];
        public static array $transactions = [];

        /** Joomla's Live Site ($live_site in configuration.php). */
        public static string $liveSite = '';

        /** Failures to stand in for: a status VirtueMart does not write, a row the plugin table loses, a connection not read. */
        public static bool $failStatusUpdates = false;
        public static bool $failRowWrites = false;
        public static bool $failConnectionRead = false;

        /** Every stylesheet and script a page was given. */
        public static array $assets = [];

        /** @var array<string, array<string, string>> Joomla's cache, by group and id: it lasts across requests, as the site's does */
        public static array $cache = [];

        /** @var array<string, int> The lifetime, in minutes, each cache group was last given */
        public static array $cacheLifetimes = [];

        public static bool $cartEmptied = false;
        public static bool $cartSaved = false;

        /** A shop connected to a project (its shops' keys of the merchant API), in sandbox mode, with no order yet. */
        public static function reset(): void
        {
            self::$siteSecret         = self::SITE_SECRET;
            self::$siteRoot           = self::SITE_ROOT;
            self::$client             = 'site';
            self::$user               = null;
            self::$userMayEditPlugins = false;
            self::$session            = [];
            self::$databaseWritable   = false;
            self::$row                = (object) [
                'extension_id' => 42,
                'params'       => '{"sandbox":"1"}',
                'custom_data'  => json_encode(self::connection()),
            ];
            self::$orders             = [];
            self::$pluginRows         = [];
            self::$histories           = [];
            self::$tableColumns        = self::TABLE_COLUMNS;
            self::$alters              = [];
            self::$liveSite            = '';
            self::$failStatusUpdates   = false;
            self::$failRowWrites       = false;
            self::$failHistoryWrites   = false;
            self::$loseHistoryComments = false;
            self::$lockedMethod        = null;
            self::$failConnectionRead  = false;
            self::$writesBeforeFailure = null;
            self::$methods    = [
                self::METHOD_ID    => self::method(),
                self::OTHER_METHOD => (object) ['virtuemart_paymentmethod_id' => self::OTHER_METHOD, 'payment_element' => 'standard'],
            ];
            self::$texts      = parse_ini_file(__DIR__ . '/../../language/en-GB/plg_vmpayment_paymenthood.ini', false, INI_SCANNER_RAW) ?: [];
            self::$http       = null;
            self::$transports = ['socket', 'curl', 'stream'];
            self::$cache          = [];
            self::$cacheLifetimes = [];

            // The vendor's currency alone (a check's own payment currency goes with the shop)
            \shopFunctions::$codes     = [];
            \vmPSPlugin::$rates        = [];
            FakeVendorModel::$accepted = '47';

            self::request();
        }

        /** The next request: what the plugin did and was asked starts over, the shop's data stays. */
        public static function request(array $query = []): void
        {
            self::$query          = $query;
            self::$post           = [];
            self::$requestMethod  = 'GET';
            self::$formTokenValid = false;
            self::$manager        = false;
            self::$allHeaders     = [];
            self::$body           = '';
            self::$messages       = [];
            self::$headers        = [];
            self::$redirect       = null;
            self::$logs           = [];
            self::$httpCalls      = [];
            self::$orderReads     = [];
            self::$statusUpdates  = [];
            self::$pluginWrites   = [];
            self::$locks          = [];
            self::$transactions    = [];
            self::$assets          = [];
            self::$cartEmptied     = false;
            self::$cartSaved       = false;
            self::$connectionReads = 0;

            foreach (array_keys($_SERVER) as $name) {
                if (strpos($name, 'HTTP_') === 0 || strpos($name, 'REDIRECT_HTTP_') === 0) {
                    unset($_SERVER[$name]);
                }
            }

            http_response_code(200);
        }

        /**
         * The connection as ConnectionStore keeps it: a connect's, of the shops' keys, or, where $keys is false, one a
         * connect before 2.2.0 stored, with the tokens of the API the plugin used then and no shop ids.
         */
        public static function connection(bool $keys = true): array
        {
            return [
                'project_id'                     => self::PROJECT_ID,
                'project_name'                   => 'Check shop',
                'site_url'                       => $keys ? self::SITE_ROOT : '',
                'live_app_id'                    => self::LIVE_APP,
                'live_token'                     => $keys ? self::LIVE_KEY : self::LIVE_OLD_TOKEN,
                'live_shop_id'                   => $keys ? self::LIVE_SHOP : '',
                'live_webhook_secret'            => self::LIVE_WEBHOOK_TOKEN,
                'live_webhook_signing_secret'    => self::LIVE_SIGNING_SECRET,
                'live_events'                    => $keys ? '1' : '',
                'sandbox_app_id'                 => self::SANDBOX_APP,
                'sandbox_token'                  => $keys ? self::SANDBOX_KEY : self::SANDBOX_OLD_TOKEN,
                'sandbox_shop_id'                => $keys ? self::SANDBOX_SHOP : '',
                'sandbox_webhook_secret'         => self::SANDBOX_WEBHOOK_TOKEN,
                'sandbox_webhook_signing_secret' => self::SANDBOX_SIGNING_SECRET,
                'sandbox_events'                 => $keys ? '1' : '',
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

        /**
         * VirtueMart's getOrder() of an order: its details, the bill-to one being the order with its address. Of an id that
         * is no order, the details are empty, as VirtueMart's are.
         */
        public static function orderArray(int $id): array
        {
            if (!isset(self::$orders[$id])) {
                return ['details' => [], 'items' => [], 'history' => [], 'calc_rules' => []];
            }

            $orderBT = clone self::$orders[$id];

            return ['details' => ['BT' => $orderBT, 'ST' => clone $orderBT], 'items' => [], 'history' => [], 'calc_rules' => []];
        }

        /**
         * Bind a payment to the order on a row of the plugin table, as the pay step does, owed $owed EUR, with the state, the
         * revision and the notes an apply wrote ('' for none yet).
         */
        public static function recordPayment(int $orderId, string $paymentId, string $appId, string $state = '', float $owed = 12.5,
            string $revision = '', string $notes = ''): void
        {
            $id = count(self::$pluginRows) + 1;

            self::$pluginRows[$id] = [
                'id'                        => $id,
                'virtuemart_order_id'       => $orderId,
                'paymenthood_payment_id'    => $paymentId,
                'paymenthood_app_id'        => $appId,
                'paymenthood_payment_state' => $state,
                'paymenthood_revision'      => $revision,
                'paymenthood_notes'         => $notes,
                'paymenthood_cart_emptied'  => '',
                'payment_order_total'       => $owed,
                'payment_currency'          => 'EUR',
            ];
        }

        /** Whether a transaction is open: one started, and not committed or rolled back yet. */
        public static function inTransaction(): bool
        {
            return end(self::$transactions) === 'start';
        }

        /** Run $run with php://input holding $body, as an event's request has it. */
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
            if (self::$texts === []) {
                self::$texts = parse_ini_file(__DIR__ . '/../../language/en-GB/plg_vmpayment_paymenthood.ini', false, INI_SCANNER_RAW) ?: [];
            }

            return self::$texts[$key] ?? $key;
        }

        public static function log(string $line, int $priority = 64): void
        {
            self::$logs[]      = $line;
            self::$allLogs[]   = $line;
            self::$allLevels[] = $priority;
        }
    }

    /** php://input of an event's request; any other php:// stream does not open while it stands in. */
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
            if ($name === 'live_site') {
                return World::$liveSite;
            }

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

        public function isClient($identifier): bool
        {
            return $identifier === World::$client;
        }

        public function getIdentity()
        {
            return World::$user === null ? null : new FakeUser(World::$user);
        }

        public function getInput(): FakeInput
        {
            return new FakeInput();
        }

        public function getSession(): FakeSession
        {
            return new FakeSession();
        }

        public function getDocument(): FakeDocument
        {
            return new FakeDocument();
        }
    }

    /** Joomla's cache controller of a group, as far as the plugin's providers field uses it: whatever it stores, for as long as it lasts. */
    final class FakeCache
    {
        private string $group;

        public function __construct(string $group)
        {
            $this->group = $group;
        }

        public function setCaching($enabled): void
        {
        }

        public function setLifeTime($minutes): void
        {
            World::$cacheLifetimes[$this->group] = (int) $minutes;
        }

        /** @return string|false */
        public function get($id, $group = null)
        {
            return World::$cache[$this->group][(string) $id] ?? false;
        }

        public function store($data, $id, $group = null): bool
        {
            World::$cache[$this->group][(string) $id] = (string) $data;

            return true;
        }
    }

    final class FakeUser
    {
        public $id;
        public $guest;

        public function __construct(\stdClass $user)
        {
            $this->id    = $user->id ?? 0;
            $this->guest = $user->guest ?? true;
        }

        public function authorise($action, $assetname = null): bool
        {
            return World::$userMayEditPlugins;
        }
    }

    final class FakeInput
    {
        public FakeInputSource $post;
        public FakeInputSource $get;

        public function __construct()
        {
            $this->post = new FakeInputSource(World::$post);
            $this->get  = new FakeInputSource(World::$query);
        }

        public function getMethod(): string
        {
            return World::$requestMethod;
        }
    }

    final class FakeInputSource
    {
        private array $values;

        public function __construct(array $values)
        {
            $this->values = $values;
        }

        public function get($name, $default = null, $filter = 'cmd')
        {
            return array_key_exists($name, $this->values) ? $this->values[$name] : $default;
        }
    }

    final class FakeSession
    {
        public function get($name, $default = null)
        {
            return World::$session[$name] ?? $default;
        }

        public function set($name, $value)
        {
            World::$session[$name] = $value;

            return $value;
        }

        public function remove($name): void
        {
            unset(World::$session[$name]);
        }
    }

    final class FakeDocument
    {
        public function addStyleSheet($url, $options = [], $attributes = [])
        {
            World::$assets[] = (string) $url;

            return $this;
        }

        public function addScript($url, $options = [], $attributes = [])
        {
            World::$assets[] = (string) $url;

            return $this;
        }

        public function addStyleDeclaration($content, $type = 'text/css')
        {
            return $this;
        }

        public function addScriptDeclaration($content, $type = 'text/javascript')
        {
            return $this;
        }

        public function getWebAssetManager(): self
        {
            return $this;
        }

        public function addInlineScript(...$arguments): self
        {
            return $this;
        }
    }

    final class FakeQuery
    {
        public string $type = '';
        public array $columns = [];
        public string $table = '';
        public array $sets = [];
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
            $this->sets[] = (string) $set;

            return $this;
        }

        public function where($where): self
        {
            $this->wheres[] = (string) $where;

            return $this;
        }

        public function order($columns): self
        {
            return $this;
        }

        public function setLimit($limit = 0, $offset = 0): self
        {
            return $this;
        }
    }

    /**
     * The plugin's row of #__extensions, the plugin's payment table, the order query of the pay step (loadVmOrder) and
     * the lock of an order's row. A write of the plugin's row of #__extensions changes it only where the check allows
     * writes (World::$databaseWritable, the connect's); anywhere else it fails the check. The payment table takes the
     * plugin's updates of its rows, unless the check has it lose them (World::$failRowWrites).
     */
    final class FakeDatabase
    {
        public const PAYMENT_TABLE = '`#__virtuemart_payment_plg_paymenthood`';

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

        public function transactionStart($asSavepoint = false): void
        {
            World::$transactions[] = 'start';
        }

        public function transactionCommit($toSavepoint = false): void
        {
            World::$transactions[] = 'commit';
        }

        public function transactionRollback($toSavepoint = false): void
        {
            World::$transactions[] = 'rollback';
        }

        public function loadAssoc(): ?array
        {
            $query = $this->query;

            // the lock of an order's row: its status, its payment method, its total and its payment currency as they are
            if (is_string($query) && preg_match('/\ASELECT `order_status`, `virtuemart_paymentmethod_id`, `order_total`, `payment_currency_id`'
                . ' FROM `#__virtuemart_orders` WHERE `virtuemart_order_id` = (\d+) FOR UPDATE\z/', $query, $match) === 1) {
                World::$locks[] = (int) $match[1];
                $order          = World::$orders[(int) $match[1]] ?? null;

                return $order === null ? null : ['order_status' => $order->order_status,
                    'virtuemart_paymentmethod_id' => (string) (World::$lockedMethod ?? $order->virtuemart_paymentmethod_id),
                    'order_total' => number_format((float) $order->order_total, 5, '.', ''), 'payment_currency_id' => (string) $order->payment_currency_id];
            }

            if ($query instanceof FakeQuery && $query->table === self::PAYMENT_TABLE) {
                return $this->latestPaymentRow($query);
            }

            if (!$query instanceof FakeQuery || !$this->isForThePluginRow($query)) {
                return null;
            }

            World::$connectionReads++;

            if (World::$failConnectionRead) {
                throw new \RuntimeException('The database went away.');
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
            $query = $this->query;

            // the id of an order's latest history entry
            if (is_string($query) && preg_match('/\ASELECT MAX\(`virtuemart_order_history_id`\) FROM `#__virtuemart_order_histories`'
                . ' WHERE `virtuemart_order_id` = (\d+)\z/', $query, $match) === 1) {
                $ids = array_keys(array_filter(World::$histories, static function (array $entry) use ($match): bool {
                    return $entry['order'] === (int) $match[1];
                }));

                return $ids === [] ? null : (string) max($ids);
            }

            $row = $this->loadAssoc();

            return $row === null ? null : (array_values($row)[0] ?? null);
        }

        /** The comments of an order's history entries after one, as the note's read-back asks for them. */
        public function loadColumn(): array
        {
            $query = $this->query;

            if (!is_string($query) || preg_match('/\ASELECT `comments` FROM `#__virtuemart_order_histories` WHERE `virtuemart_order_id` = (\d+)'
                . ' AND `virtuemart_order_history_id` > (\d+)\z/', $query, $match) !== 1) {
                throw new \LogicException('A read the stand-in does not answer: ' . print_r($query, true));
            }

            $comments = [];
            foreach (World::$histories as $id => $entry) {
                if ($entry['order'] === (int) $match[1] && $id > (int) $match[2]) {
                    $comments[] = $entry['comments'];
                }
            }

            return $comments;
        }

        /** The rows the last update changed. */
        public function getAffectedRows(): int
        {
            return World::$affectedRows;
        }

        // ── The update script's reads and writes of the plugin table's columns ──

        public function replacePrefix($sql, $prefix = '#__'): string
        {
            return str_replace($prefix, 'jos_', (string) $sql);
        }

        public function getTableList(): array
        {
            return World::$tableColumns === null ? ['jos_extensions', 'jos_virtuemart_orders']
                : ['jos_extensions', 'jos_virtuemart_orders', 'jos_virtuemart_payment_plg_paymenthood'];
        }

        public function getTableColumns($table, $typeOnly = true): array
        {
            if ($table !== '#__virtuemart_payment_plg_paymenthood' || World::$tableColumns === null) {
                throw new \RuntimeException('No such table: ' . $table);
            }

            return World::$tableColumns;
        }

        /** loadVmOrder()'s query: the order with its bill-to address. */
        public function loadObject()
        {
            $query = $this->query;

            if (!is_string($query) || preg_match('/`virtuemart_order_id` = (\d+)/', $query, $match) !== 1) {
                return null;
            }

            World::$orderReads[] = 'loadVmOrder';
            $order = World::$orders[(int) $match[1]] ?? null;

            return $order === null ? null : (object) ((array) $order + [
                'first_name' => 'Ada',
                'last_name'  => 'Buyer',
                'email'      => 'ada@example.com',
                'phone_1'    => '',
            ]);
        }

        public function execute(): bool
        {
            $query = $this->query;

            if ($query instanceof FakeQuery && $query->type === 'update' && $query->table === self::PAYMENT_TABLE) {
                return $this->updatePaymentRow($query);
            }

            // a column added to the plugin table, unless the check has the table refuse its writes
            if (is_string($query) && World::$tableColumns !== null
                && preg_match('/\AALTER TABLE `#__virtuemart_payment_plg_paymenthood` ADD `(\w+)` (\S+)\z/', $query, $match) === 1) {
                if (World::$failRowWrites) {
                    throw new \RuntimeException('ALTER command denied to user for table jos_virtuemart_payment_plg_paymenthood');
                }

                World::$alters[]                = $query;
                World::$tableColumns[$match[1]] = $match[2];

                return true;
            }

            if (!World::$databaseWritable || !$query instanceof FakeQuery || $query->type !== 'update' || !$this->isForThePluginRow($query)) {
                throw new \LogicException('A check wrote to the database: ' . print_r($query, true));
            }

            if (World::$writesBeforeFailure !== null && World::$writesBeforeFailure-- <= 0) {
                throw new \RuntimeException('The database went away.');
            }

            foreach ($query->sets as $set) {
                World::$row->{self::column($set)} = self::value($set);
            }

            return true;
        }

        /** The plugin table's latest row of the order the query names, which names a payment. */
        private function latestPaymentRow(FakeQuery $query): ?array
        {
            $where = implode(' AND ', $query->wheres);

            if (preg_match('/`virtuemart_order_id` = (\d+)/', $where, $match) !== 1 || strpos($where, "`paymenthood_payment_id` <> ''") === false) {
                throw new \LogicException('A read of the payment table the stand-in does not answer: ' . $where);
            }

            $found = null;
            foreach (World::$pluginRows as $row) {
                if ((int) $row['virtuemart_order_id'] === (int) $match[1] && (string) ($row['paymenthood_payment_id'] ?? '') !== '') {
                    $found = $row;
                }
            }

            return $found;
        }

        /** An update of a row by its id; or of its cart's emptying, only where none is recorded yet (its claim). */
        private function updatePaymentRow(FakeQuery $query): bool
        {
            $where = implode(' AND ', $query->wheres);
            $claim = " AND (`paymenthood_cart_emptied` IS NULL OR `paymenthood_cart_emptied` = '')";

            if (preg_match('/\A`id` = (\d+)(' . preg_quote($claim, '/') . ')?\z/', $where, $match) !== 1 || !isset(World::$pluginRows[(int) $match[1]])) {
                throw new \LogicException('An update of the payment table the stand-in does not take: ' . $where);
            }

            World::$affectedRows = 0;

            if (World::$failRowWrites) {
                return false;
            }

            if (isset($match[2]) && (string) (World::$pluginRows[(int) $match[1]]['paymenthood_cart_emptied'] ?? '') !== '') {
                return true;
            }

            $values = [];
            foreach ($query->sets as $set) {
                $values[self::column($set)] = self::value($set);
            }

            World::$pluginRows[(int) $match[1]] = $values + World::$pluginRows[(int) $match[1]];
            World::$pluginWrites[] = $values;
            World::$affectedRows = 1;

            return true;
        }

        private static function column(string $set): string
        {
            if (preg_match("/\\A`(\\w+)` = '(.*)'\\z/s", $set, $match) !== 1) {
                throw new \LogicException('A write the stand-in does not read: ' . $set);
            }

            return $match[1];
        }

        private static function value(string $set): string
        {
            preg_match("/\\A`(\\w+)` = '(.*)'\\z/s", $set, $match);

            return str_replace("''", "'", $match[2]);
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

    /**
     * Joomla's HTTP client: each call is recorded with its headers, its timeout, the client's options, the transports it
     * was asked to choose from (null for Joomla's own choice) and the one it got. A 3xx with a Location is followed, with
     * the same headers, by the socket transport always and by the others unless follow_location is false, as Joomla's are.
     */
    final class FakeHttp
    {
        private array $options;
        private ?array $adapters;
        private string $transport;

        public function __construct(array $options, ?array $adapters, string $transport)
        {
            $this->options   = $options;
            $this->adapters  = $adapters;
            $this->transport = $transport;
        }

        public function get($url, $headers = [], $timeout = null)
        {
            return $this->call('GET', $url, null, $headers, $timeout);
        }

        public function post($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('POST', $url, $data, $headers, $timeout);
        }

        public function put($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('PUT', $url, $data, $headers, $timeout);
        }

        public function patch($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('PATCH', $url, $data, $headers, $timeout);
        }

        /** Joomla's order of the arguments: the body, where one is sent, comes last. */
        public function delete($url, $headers = [], $timeout = null, $data = null)
        {
            return $this->call('DELETE', $url, $data, $headers, $timeout);
        }

        private function call(string $method, string $url, $body, $headers, $timeout)
        {
            World::$httpCalls[] = [
                'method'    => $method,
                'url'       => $url,
                'body'      => $body,
                'headers'   => (array) $headers,
                'timeout'   => $timeout,
                'options'   => $this->options,
                'adapters'  => $this->adapters,
                'transport' => $this->transport,
                'locked'    => World::inTransaction(),
            ];

            if (World::$http === null) {
                throw new \RuntimeException('There is no network in the checks.');
            }

            $answer   = (World::$http)($method, $url, $body, (array) $headers);
            $code     = (int) $answer[0];
            $location = (string) ($answer[2]['Location'] ?? '');

            if ($code >= 300 && $code < 400 && $location !== ''
                && ($this->transport === 'socket' || ($this->options['follow_location'] ?? true) !== false)) {
                return $this->call($method, $location, $body, $headers, $timeout);
            }

            return (object) ['code' => $code, 'body' => $answer[1], 'headers' => (array) ($answer[2] ?? [])];
        }
    }

    final class FakeVendorModel
    {
        /** The currencies the vendor takes, by id: its own (47) unless a check adds another. */
        public static string $accepted = '47';

        public function getVendor($id = null)
        {
            return (object) ['vendor_currency' => 47];
        }

        public function getVendorAndAcceptedCurrencies($id)
        {
            return ['vendor_currency' => 47, 'all_currencies' => self::$accepted];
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

        public static function getDocument()
        {
            return new \PaymenthoodChecks\FakeDocument();
        }

        public static function getCache($group = '', $handler = 'callback', $storage = null)
        {
            return new \PaymenthoodChecks\FakeCache((string) $group);
        }

        /** Joomla's language: the plugin's en-GB file stands in for every one it loads. */
        public static function getLanguage()
        {
            return new class {
                public function load($extension = 'joomla', $basePath = '', $lang = null, $reload = false, $default = true): bool
                {
                    return true;
                }
            };
        }
    }
}

namespace Joomla\CMS\Uri {

    use PaymenthoodChecks\World;

    class Uri
    {
        public static function root($pathonly = false, $path = null)
        {
            return $pathonly ? '' : World::$siteRoot;
        }

        public static function base($pathonly = false)
        {
            return $pathonly ? '/administrator' : World::$siteRoot . 'administrator/';
        }
    }
}

namespace Joomla\CMS\Router {

    class Route
    {
        public static function _($url, $xhtml = true, $tls = 0, $absolute = false)
        {
            return '/administrator/' . $url;
        }
    }
}

namespace Joomla\CMS\Session {

    use PaymenthoodChecks\World;

    class Session
    {
        public static function checkToken($method = 'post')
        {
            return World::$formTokenValid;
        }

        public static function getFormToken($forceNew = false)
        {
            return 'f0e1d2c3b4a5968778695a4b3c2d1e0f';
        }
    }
}

namespace Joomla\CMS\Form {

    /** Joomla's form field, as far as the plugin's fields use it: they render themselves. */
    abstract class FormField
    {
        protected $type;

        public function __construct($form = null)
        {
        }
    }
}

namespace Joomla\CMS\Language {

    use PaymenthoodChecks\World;

    /** Joomla's text, from the plugin's en-GB file. */
    class Text
    {
        public static function _($string, $jsSafe = false, $interpretBackSlashes = true, $script = false)
        {
            return World::text((string) $string);
        }

        public static function sprintf($string, ...$arguments)
        {
            return vsprintf(World::text((string) $string), $arguments);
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
            World::log((string) $entry, (int) $priority);
        }
    }
}

namespace Joomla\CMS\Http {

    use PaymenthoodChecks\World;

    class HttpFactory
    {
        /** The first of the transports asked for (or of Joomla's order where none are) that the server has, as Joomla's. */
        public static function getHttp($options = [], $adapters = null)
        {
            $asked = $adapters === null ? null : (array) $adapters;

            foreach ($asked ?? World::$transports as $adapter) {
                if (in_array($adapter, World::$transports, true)) {
                    return new \PaymenthoodChecks\FakeHttp(is_array($options) ? $options : [], $asked, (string) $adapter);
                }
            }

            throw new \RuntimeException('No transport driver available.');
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

        public static function sprintf($key, ...$arguments)
        {
            return vsprintf(World::text((string) $key), $arguments);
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

        /** VirtueMart's: the status and a history entry with the comments, the buyer told where customer_notified is 1. */
        public function updateStatusForOneOrder($virtuemart_order_id, $inputOrder, $useTriggers = true)
        {
            $inputOrder = (array) $inputOrder;

            if (World::$failStatusUpdates) {
                return false;
            }

            World::$statusUpdates[] = [(int) $virtuemart_order_id, $inputOrder['order_status'], $inputOrder['comments'] ?? '',
                (int) ($inputOrder['customer_notified'] ?? 0)];
            World::$orders[(int) $virtuemart_order_id]->order_status = $inputOrder['order_status'];

            // its history entry, which VirtueMart writes and does not check, its line breaks as <br />
            if (!World::$failHistoryWrites) {
                World::$histories[count(World::$histories) + 1] = ['order' => (int) $virtuemart_order_id,
                    'comments' => World::$loseHistoryComments ? '' : nl2br((string) ($inputOrder['comments'] ?? ''))];
            }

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
        /** What a currency's id reads as: the vendor's currency, EUR, unless a check sets another, or none (''). */
        public static string $code = 'EUR';

        /** The codes of a check's other currencies, by id (a payment currency that is not the vendor's): the rest read as $code. */
        public static array $codes = [];

        public static function getCurrencyByID($id, $fld = 'currency_name')
        {
            return self::$codes[(int) $id] ?? self::$code;
        }
    }

    /** VirtueMart's base of a payment plugin, as far as the plugin's pay step, return page, events and list use it. */
    class vmPSPlugin
    {
        public $_name = 'paymenthood';
        public $_tablename = '#__virtuemart_payment_plg_paymenthood';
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

        /** VirtueMart's: a new row of the plugin table, unless the check has the table lose it (its errors are swallowed). */
        protected function storePSPluginInternalData($values, $primaryKey = 0, $preload = false)
        {
            World::$pluginWrites[] = $values;

            if (!World::$failRowWrites) {
                $id                     = count(World::$pluginRows) + 1;
                World::$pluginRows[$id] = ['id' => $id] + $values;
            }

            return $values;
        }

        protected function renderPluginName($plugin)
        {
            return (string) ($plugin->payment_name ?? '');
        }

        /** VirtueMart's list of the cart's payment methods: each of this plugin's that its conditions let through. */
        public function displayListFE($cart, $selected, &$htmlIn)
        {
            $listed = false;

            foreach (World::$methods as $method) {
                if ($method->payment_element !== $this->_name || !$this->checkConditions($cart, clone $method, [])) {
                    continue;
                }

                $htmlIn[] = $this->renderPluginName(clone $method);
                $listed   = true;
            }

            return $listed;
        }

        protected function checkConditions($cart, $method, $cart_prices)
        {
            return true;
        }

        /** A check's rates from the vendor's currency, by currency id: any other id is the vendor's own (1). */
        public static array $rates = [];

        /** VirtueMart's: an amount of the vendor's currency in another, at its rate, rounded to two decimals whatever the currency. */
        static function getAmountInCurrency($amount, $currencyId)
        {
            $value = round((float) $amount * (self::$rates[(int) $currencyId] ?? 1.0), 2);

            return ['value' => $value, 'display' => number_format($value, 2)];
        }
    }
}
