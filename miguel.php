<?php
/**
 * 2023 Servantes
 *
 * This file is licenced under the Software License Agreement.
 * With the purchase or the installation of the software in your application
 * you accept the licence agreement.
 *
 * You must not modify, adapt or create derivative works of this source code
 *
 *  @author Pavel Vejnar <vejnar.p@gmail.com>
 *  @copyright  2022 - 2025 Servantes
 *  @license LICENSE.txt
 */
require_once 'src/utils/miguel-settings.php';
require_once 'src/utils/miguel-api-response.php';
require_once 'src/utils/miguel-api-create-order-item.php';
require_once 'src/utils/miguel-api-create-order-request.php';
require_once 'src/utils/miguel-api-outbound-order-request.php';
require_once 'src/utils/miguel-api-outbound-order-creator.php';
require_once 'src/utils/miguel-api-order-payment.php';
require_once 'src/utils/miguel-api-order-cancel.php';
require_once 'src/utils/miguel-api-v2-order-request.php';
require_once 'src/utils/miguel-api-v2-order-mapper.php';
require_once 'src/utils/miguel-order-removal.php';
require_once 'src/utils/miguel-api-error.php';
require_once 'src/utils/miguel-api-dispatcher.php';
require_once 'src/utils/miguel-error-reporter.php';
require_once 'src/utils/polyfill-getallheaders.php';

use Miguel\Utils\MiguelApiCreateOrderRequest;
use Miguel\Utils\MiguelApiError;
use Miguel\Utils\MiguelApiOrderCancel;
use Miguel\Utils\MiguelApiOrderPayment;
use Miguel\Utils\MiguelApiOutboundOrderCreator;
use Miguel\Utils\MiguelApiOutboundOrderRequest;
use Miguel\Utils\MiguelApiResponse;
use Miguel\Utils\MiguelApiV2OrderMapper;
use Miguel\Utils\MiguelApiV2OrderRequest;
use Miguel\Utils\MiguelErrorReporter;
use Miguel\Utils\MiguelOrderRemoval;
use Miguel\Utils\MiguelSettings;

// uncomment this line for debugging (look for debug.log in the module directory)
// define('_LOGGER_', 1);

if (!defined('_PS_VERSION_')) {
    exit;
}

// PaymentModule provides the native validateOrder() workflow used for mobile
// orders. Miguel still does not expose a checkout payment option; it creates
// the order in the configured unpaid bank-wire state only.
class Miguel extends PaymentModule
{
    public const HOOKS = [
        'displayAdminOrderMainBottom',
        'header',
        'actionOrderStatusUpdate', // called when the order status is changed
        'actionEmailSendBefore', // suppress customer mail for API-created unpaid orders
        'displayCustomerAccount', // called when the customer account is displayed
        'actionCronJob', // called by the "Cron tasks manager" module; sends the buffered error reports
        'actionOrderSlipAdd', // called when a credit slip (partial refund) is issued
    ];

    /** Seconds to wait for the connect POST during upgrade so the upgrade screen never hangs. */
    public const CONNECT_TIMEOUT = 10;

    /**
     * @var Miguel|null
     */
    private static $sharedInstance;

    /** @var bool Request-local flag set only around native outbound creation. */
    private static $suppressOutboundOrderEmail = false;

    /** @var bool Request-local guard against sending a Miguel-created order back to Miguel. */
    private static $suppressOutboundOrderSync = false;

    private $_logger;

    public function __construct()
    {
        $this->name = 'miguel';
        $this->tab = 'administration';
        $this->version = '1.6.0';
        $this->author = 'Servantes';
        $this->need_instance = 1;
        $this->bootstrap = true;
        $this->module_key = '713c24e9747f0c1fdb078e247f53cc14';

        parent::__construct();

        $this->displayName = $this->l('Miguel');
        $this->description = $this->l('Sell your e-books and audiobooks directly on your e-shop.');
        $this->confirmUninstall = $this->l('Are you sure you want to remove the add-on?');
        $this->ps_versions_compliancy = ['min' => '1.7', 'max' => '9.99.99'];

        if (defined('_LOGGER_')) {
            $this->_logger = new FileLogger(0); // 0 == debug level, logDebug() won’t work without this.
            $this->_logger->setFilename(_PS_ROOT_DIR_ . '/modules/miguel/debug.log');
        }
    }

    public static function createInstance()
    {
        if (null != self::$sharedInstance) {
            return self::$sharedInstance;
        }

        return new Miguel();
    }

    public static function setSharedInstance($instance)
    {
        self::$sharedInstance = $instance;
    }

    /**
     * Public accessor for the module's Context.
     *
     * The base module context property is protected, so the procedural
     * entry-point shims (products.php, orders.php, order-state-callback.php)
     * cannot read it directly. Exposing it here lets those scripts reuse the
     * context the module already holds instead of reaching for the global
     * context singleton.
     *
     * @return Context
     */
    public function hookDisplayAdminOrderMainBottom($params)
    {
        require_once __DIR__ . '/src/utils/miguel-order-pickup-point.php';

        return Miguel\Utils\MiguelOrderPickupPoint::render((int) ($params['id_order'] ?? 0));
    }

    public function getContext()
    {
        return $this->context;
    }

    public function install()
    {
        MiguelSettings::reset();

        include dirname(__FILE__) . '/src/sql/install.php';

        return parent::install()
            && $this->registerHook(static::HOOKS);
    }

    public function uninstall()
    {
        MiguelSettings::deleteAll();
        MiguelErrorReporter::deleteAll();

        // here is normal uninstall process, because of comments and other lint issues I have deleted the file
        // include dirname(__FILE__) . '/src/sql/uninstall.php';

        return parent::uninstall();
    }

    public function isUsingNewTranslationSystem()
    {
        return false;
    }

    /**
     * Load the configuration form.
     */
    public function getContent()
    {
        $saved = false;

        /*
         * If values have been submitted in the form, process.
         */
        if (((bool) Tools::isSubmit('submitMiguelModule')) == true) {
            $this->postProcess();
            $saved = true;
        }

        // kontrola api
        $module_state = 'info_setup_module';
        $api_configuration = $this->getCurrentApiConfiguration();
        if (false == $api_configuration) { // není vložena url nebo token, tak nemohu aktivovat
            if (MiguelSettings::getEnabled()) {
                MiguelSettings::setEnabled(false);
                $module_state = 'info_setup_module_first';
            } else {
                $module_state = 'info_setup_module';
            }
        } elseif ($api_configuration['api_enable']) { // je povoleno api, validuji token
            $test_key = $this->connectToMiguel();
            if (false == $test_key) {
                $module_state = 'warning_api_fail';
                // pokud se nepodaří přihlásit, tak deaktivuji API
                MiguelSettings::setEnabled(false);
            } else {
                $module_state = 'success_api_ok';
            }
        } else {
            $module_state = 'info_setup_module_activate';
        }

        $module_state_color = 'info';
        if ($module_state === 'info_setup_module') {
            $module_state_color = 'info';
        } elseif ($module_state === 'info_setup_module_first') {
            $module_state_color = 'warning';
        } elseif ($module_state === 'info_setup_module_activate') {
            $module_state_color = 'warning';
        } elseif ($module_state === 'warning_api_fail') {
            $module_state_color = 'danger';
        } elseif ($module_state === 'success_api_ok') {
            $module_state_color = 'success';
        } else {
            $module_state_color = 'danger';
        }

        $this->context->smarty->assign('saved', $saved);
        $this->context->smarty->assign('module_state', $module_state);
        $this->context->smarty->assign('module_state_color', $module_state_color);

        $this->context->smarty->assign('module_dir', $this->_path);

        $output = $this->context->smarty->fetch($this->local_path . 'views/templates/admin/configure.tpl');

        return $output . $this->renderForm();
    }

    /**
     * Create the form that will be displayed in the configuration of your module.
     */
    protected function renderForm()
    {
        $this->context->controller->addJS($this->_path . 'views/js/back.js');
        $this->context->controller->addCSS($this->_path . 'views/css/back.css');

        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitMiguelModule';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false) . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = [
            'fields_value' => $this->getConfigFormValues(), /* Add values for your inputs */
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        return $helper->generateForm([$this->getConfigForm()]);
    }

    /**
     * Create the structure of your form.
     */
    protected function getConfigForm()
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Settings'),
                    'icon' => 'icon-cogs',
                ],
                'input' => array_filter([
                    [
                        'type' => 'select',
                        'label' => $this->l('Miguel server environment'),
                        'name' => MiguelSettings::API_SERVER_KEY,
                        'desc' => $this->l('For normal operation, choose the production.'),
                        'default_value' => MiguelSettings::ENV_PROD,
                        'options' => [
                            'query' => [
                                ['id' => MiguelSettings::ENV_PROD, 'name' => $this->l('Production')],
                                ['id' => MiguelSettings::ENV_STAGING, 'name' => $this->l('Staging')],
                                ['id' => MiguelSettings::ENV_TEST, 'name' => $this->l('Test')],
                                ['id' => MiguelSettings::ENV_OWN, 'name' => $this->l('Custom')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Miguel server\'s custom address'),
                        'name' => MiguelSettings::API_SERVER_OWN_KEY,
                        'desc' => $this->l('The address will be used if you have chosen a custom production environment.'),
                        'class' => 'input_server',
                        'default_value' => '',
                        'hint' => $this->l('Contact us to get the address.'),
                        'visible' => false,
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('API key'),
                        'name' => MiguelSettings::API_TOKEN_PRODUCTION_KEY,
                        'hint' => $this->l('To obtain an API key, use the link from the Documentation.'),
                        'desc' => $this->l('Using the API key, your e-shop will securely communicate with our server.'),
                        'class' => 'input_server',
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('API key - Staging'),
                        'name' => MiguelSettings::API_TOKEN_STAGING_KEY,
                        'hint' => $this->l('To obtain an API key, use the link from the Documentation.'),
                        'desc' => $this->l('Using the API key, your e-shop will securely communicate with our server.'),
                        'class' => 'input_server',
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('API key - Test'),
                        'name' => MiguelSettings::API_TOKEN_TEST_KEY,
                        'hint' => $this->l('To obtain an API key, use the link from the Documentation.'),
                        'desc' => $this->l('Using the API key, your e-shop will securely communicate with our server.'),
                        'class' => 'input_server',
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('API key - Custom'),
                        'name' => MiguelSettings::API_TOKEN_OWN_KEY,
                        'hint' => $this->l('To obtain an API key, use the link from the Documentation.'),
                        'desc' => $this->l('Using the API key, your e-shop will securely communicate with our server.'),
                        'class' => 'input_server',
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Automatic order status change') . '<br><span class="miguel-label-sub">' . $this->l('The user has only purchased books from Miguel') . '</span>',
                        'name' => MiguelSettings::NEW_STATE_AUTO_CHANGE_MIGUEL_ONLY_KEY,
                        'desc' => $this->l('Set if you want to automatically change the status after the order is completed.'),
                        'default_value' => 'NEW_STATE_AUTO_CHANGE_MIGUEL_ONLY',
                        'options' => [
                            'query' => $this->getOrderStatesQuerySelector(),
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Automatic order status change') . '<br><span class="miguel-label-sub">' . $this->l('User has purchased books from Miguel and other products') . '</span>',
                        'name' => MiguelSettings::NEW_STATE_AUTO_CHANGE_MIGUEL_OTHERS_KEY,
                        'desc' => $this->l('Set if you want to automatically change the status after the order is completed.'),
                        'default_value' => 'NEW_STATE_AUTO_CHANGE_MIGUEL_OTHERS',
                        'options' => [
                            'query' => $this->getOrderStatesQuerySelector(),
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'multiple' => true,
                        'class' => 'chosen',
                        'label' => $this->l('Order states that remove the order from Miguel'),
                        'name' => MiguelSettings::REMOVING_ORDER_STATES_KEY . '[]',
                        'desc' => $this->l('Reaching one of these states takes the e-books away from the customer. An order whose every line was refunded by credit slips is removed too.'),
                        'options' => [
                            'query' => array_slice($this->getOrderStatesQuerySelector(), 1), // without "Do not change status"
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Enable Miguel add-on'),
                        'name' => MiguelSettings::API_ENABLE_KEY,
                        'desc' => '',
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                            ],
                        ],
                    ],
                ]),
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    public function getOrderStatesQuerySelector()
    {
        $order_state = new OrderState(1); // jen nutné vložit nějaké id
        $order_states = $order_state->getOrderStates($this->context->language->id); // id je id jazyka, 1 je pravděpodobně vždy angličtina?

        $query = [];

        $query[] = [
            'id' => 0,
            'name' => $this->l('Do not change status'),
        ];

        foreach ($order_states as $key => $state) {
            $query[] = [
                'id' => $state['id_order_state'],
                'name' => $state['name'],
            ];
        }

        return $query;
    }

    /**
     * Set values for the inputs.
     */
    protected function getConfigFormValues()
    {
        return MiguelSettings::getAll() + [
            MiguelSettings::REMOVING_ORDER_STATES_KEY . '[]' => MiguelSettings::getRemovingOrderStates(),
        ];
    }

    /**
     * Save form data.
     */
    protected function postProcess()
    {
        foreach (array_keys(MiguelSettings::getAll()) as $key) {
            MiguelSettings::save($key, Tools::getValue($key));
        }

        // Nothing selected submits nothing: the merchant asks for no state to remove orders.
        $removingStates = Tools::getValue(MiguelSettings::REMOVING_ORDER_STATES_KEY);
        MiguelSettings::setRemovingOrderStates(is_array($removingStates) ? $removingStates : []);
    }

    /**
     * Add the CSS & JavaScript files you want to be added on the FO.
     *
     * @return void
     */
    public function hookHeader()
    {
        $this->context->controller->addJS($this->_path . '/views/js/front.js');
        $this->context->controller->addCSS($this->_path . '/views/css/front.css');
    }

    /**
     * @param array<string,mixed> $params
     *
     * @return array<string,mixed>|false
     */
    public function createOrderDetailArray($params)
    {
        if (false == isset($params['id_order'])) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('hookActionOrderStatusUpdate: Params not set');
            }

            return false;
        }
        $order = new Order((int) $params['id_order']);
        if (false == Validate::isLoadedObject($order)) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('hookActionOrderStatusUpdate: Cannot create new Order: ' . $params['id_order']);
            }

            return false;
        }
        $customer = new Customer($order->id_customer);
        if (false == Validate::isLoadedObject($customer)) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('hookActionOrderStatusUpdate: Cannot create new Customer: ' . $order->id_customer . ', id_order: ' . $params['id_order']);
            }

            return false;
        }
        $currency = new Currency($order->id_currency);
        if (false == Validate::isLoadedObject($currency)) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('hookActionOrderStatusUpdate: Cannot create new Currency: ' . $order->id_currency . ', id_order: ' . $params['id_order']);
            }

            return false;
        }
        $address_invoice = new Address($order->id_address_invoice);
        if (false == Validate::isLoadedObject($address_invoice)) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('hookActionOrderStatusUpdate: Cannot create new Address: ' . $order->id_address_invoice . ', id_order: ' . $params['id_order']);
            }

            return false;
        }
        $language = new Language($customer->id_lang);
        if (false == Validate::isLoadedObject($language)) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('hookActionOrderStatusUpdate: Cannot create new Language: ' . $customer->id_lang . ', id_order: ' . $params['id_order']);
            }

            return false;
        }
        $order_detail = OrderDetail::getList($params['id_order']);

        if (defined('_LOGGER_')) {
            $this->_logger->logDebug('Order reference: ' . $order->reference);
        }

        $body_orders = [];
        $body_orders['id'] = (int) $order->id;
        $body_orders['code'] = $order->reference;
        $body_orders['user'] = [
            'id' => (string) $order->id_customer,
            'full_name' => $customer->firstname . ' ' . $customer->lastname,
            'email' => $customer->email,
            'address' => MiguelApiCreateOrderRequest::composeAddress($address_invoice),
            'lang' => $language->iso_code,
        ];
        $body_orders['billing_address'] = MiguelApiCreateOrderRequest::structureAddress($address_invoice);
        $address_delivery = new Address((int) $order->id_address_delivery);
        $body_orders['shipping_address'] = MiguelApiCreateOrderRequest::structureAddress($address_delivery);
        $body_orders['created_date'] = date(DATE_ISO8601, strtotime($order->date_add));
        $body_orders['purchase_date'] = date(DATE_ISO8601, strtotime($order->date_add));
        if (isset($params['getUpdatedOrders'])) {
            // A credit slip does not touch the order's date_upd; the later of the two is when the order last changed.
            $updated = $order->date_upd;
            if (!empty($params['slip_date_upd']) && strtotime($params['slip_date_upd']) > strtotime($updated)) {
                $updated = $params['slip_date_upd'];
            }
            $body_orders['update_date'] = date(DATE_ISO8601, strtotime($updated)); // aktuální datum tam je až po provedení funkce
        }
        if (isset($params['newOrderStatus'])) {
            $body_orders['paid'] = ($params['newOrderStatus']->paid ? (true) : (false));
        } else {
            $body_orders['paid'] = ($order->hasBeenPaid() ? (true) : (false));
        }
        $body_orders['currency_code'] = $currency->iso_code;
        $state_id = isset($params['newOrderStatus']) ? (int) $params['newOrderStatus']->id : (int) $order->current_state;
        $body_orders['deleted'] = MiguelOrderRemoval::isRemoved($order, $order_detail, $state_id);
        if ($body_orders['deleted']) {
            // An older Miguel ignores `deleted` and re-creates the order its push removed: unpaid, it never processes it.
            $body_orders['paid'] = false;
        }
        // A removed order keeps its full list, so an older Miguel, which ignores `deleted`, reads it as before.
        $body_orders['products'] = MiguelApiCreateOrderRequest::createProductsArray(
            $order, $order_detail, $body_orders['deleted']);
        // Miguel does not take its app orders back from this feed, so lines refunded in full reach it by their codes.
        $body_orders['refunded_products'] = MiguelApiCreateOrderRequest::refundedProductCodes($order, $order_detail);

        if (defined('_LOGGER_')) {
            $this->_logger->logDebug('Order result: ' . json_encode($body_orders));
        }

        if (empty($body_orders['products'])) {
            // there are no products in the order (or products with reference)
            return false;
        }

        return $body_orders;
    }

    public function hookActionOrderStatusUpdate($params)
    {
        if (self::$suppressOutboundOrderSync) {
            return;
        }
        if (false == MiguelSettings::getEnabled()) {
            return;
        } // ověření, že je api povoleno

        if (false == isset($params['id_order'])) {
            return;
        }

        try {
            $order = new Order((int) $params['id_order']);
            if (false == Validate::isLoadedObject($order)) {
                return;
            }

            // The hook runs before the new state is saved, so it comes from the params.
            $newState = isset($params['newOrderStatus']) ? $params['newOrderStatus'] : null;
            $this->syncOrder(
                $order,
                null !== $newState && isset($newState->id) ? (int) $newState->id : (int) $order->current_state,
                null !== $newState ? (bool) $newState->paid : $order->hasBeenPaid()
            );
        } catch (Throwable $e) {
            // A failed sync must not break the status change — at checkout, the customer's order.
            MiguelErrorReporter::report('ORDER_SYNC_FAILED', $e->getMessage(), [
                'context' => ['orderId' => (string) (int) $params['id_order']],
            ]);
        }
    }

    /**
     * A credit slip leaves the order's state as it was, but takes lines away from the customer, maybe all of them.
     *
     * @param array<string,mixed> $params ['order' => Order, 'productList' => …, 'qtyList' => …]
     */
    public function hookActionOrderSlipAdd($params)
    {
        if (self::$suppressOutboundOrderSync || false == MiguelSettings::getEnabled()) {
            return;
        }
        if (!isset($params['order']) || !($params['order'] instanceof Order)) {
            return;
        }

        try {
            // Reloaded: the caller's object may predate the refunded quantities.
            $order = new Order((int) $params['order']->id);
            if (false == Validate::isLoadedObject($order)) {
                return;
            }
            $this->syncOrder($order, (int) $order->current_state, $order->hasBeenPaid());
        } catch (Throwable $e) {
            MiguelErrorReporter::report('ORDER_SYNC_FAILED', $e->getMessage(), [
                'context' => ['orderId' => (string) (int) $params['order']->id],
            ]);
        }
    }

    /**
     * Tell Miguel what the customer now has: a removed order (MiguelOrderRemoval) is deleted — Miguel's app orders
     * too — and any other order not created by Miguel is sent whole.
     *
     * @param Order $order
     * @param int $stateId
     * @param bool $paid
     */
    private function syncOrder(Order $order, $stateId, $paid)
    {
        $details = OrderDetail::getList($order->id);
        if (MiguelOrderRemoval::isRemoved($order, $details, $stateId)) {
            // An order with no Miguel product never reached Miguel: nothing to remove.
            if ([] !== MiguelApiCreateOrderRequest::createProductsArray($order, $details, true)) {
                $this->curlDelete('/v2/orders/' . rawurlencode($order->reference));
            }

            return;
        }
        if ($this->isMiguelOutboundOrder((int) $order->id)) {
            return;
        }

        $body_order = MiguelApiV2OrderRequest::build($order, $paid);
        if (null === $body_order) {
            // no products, or none with a reference — nothing to send
            return;
        }

        $this->curlPost('/v2/orders', $body_order);
    }

    /**
     * Send the buffered error reports. Called by the "Cron tasks manager" module at getCronFrequency().
     *
     * @param array<string,mixed> $params
     */
    public function hookActionCronJob($params = [])
    {
        MiguelErrorReporter::flush($this);
    }

    /**
     * When the "Cron tasks manager" module calls hookActionCronJob(): -1 everywhere means on every run of its
     * scheduler, which is hourly in its default (web service) mode, else as often as the merchant's crontab.
     *
     * @return array<string,int>
     */
    public function getCronFrequency()
    {
        return ['hour' => -1, 'day' => -1, 'month' => -1, 'day_of_week' => -1];
    }

    /**
     * @param string $uri
     */
    public function curlGet($uri)
    {
        $configuration = $this->getCurrentApiConfiguration();
        if (false == $configuration) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('configuration not set');
            }

            return false;
        }
        if (false == $configuration['api_enable']) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('configuration api_enable not enable');
            }

            return false;
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => 1,
            CURLOPT_URL => $configuration['url'] . $uri,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CUSTOMREQUEST => 'GET',
        ]);

        $headers = [];
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Authorization: Bearer ' . $configuration['token'];
        $headers[] = 'Accept-Language: ' . $this->getLanguageCode();
        $headers[] = 'User-Agent: ' . $this->getUserAgent();
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true); // set return type json

        $response = curl_exec($curl);

        $http_status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($curl);
        curl_close($curl);

        if (200 == $http_status) {
            $this->flushErrorReportsAfterSuccess();

            return $response;
        }

        MiguelErrorReporter::reportFailedCall('GET', $uri, $http_status, $response, $curl_error);

        return false;
    }

    /**
     * @param string $uri
     * @param array<string, string> $params
     * @param int $timeout seconds; 0 disables the explicit timeout (default)
     */
    public function curlPost($uri, array $params, $timeout = 0)
    {
        $configuration = $this->getCurrentApiConfiguration();
        if (false == $configuration) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('configuration not set');
            }

            return false;
        }
        if (false == $configuration['api_enable']) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('configuration api_enable not enable');
            }

            return false;
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => 1,
            CURLOPT_URL => $configuration['url'] . $uri,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POST => 1,
            CURLOPT_POSTFIELDS => json_encode($params),
        ]);

        if ($timeout > 0) {
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $timeout);
            curl_setopt($curl, CURLOPT_TIMEOUT, $timeout);
        }

        $headers = [];
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Authorization: Bearer ' . $configuration['token'];
        $headers[] = 'Accept-Language: ' . $this->getLanguageCode();
        $headers[] = 'User-Agent: ' . $this->getUserAgent();
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true); // set return type json

        $response = curl_exec($curl);

        $http_status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($curl);
        curl_close($curl);
        if ($http_status >= 200 && $http_status < 300) {
            $this->flushErrorReportsAfterSuccess();

            return (strlen($response) < 1) ? (true) : ($response);
        }

        MiguelErrorReporter::reportFailedCall('POST', $uri, $http_status, $response, $curl_error);

        return false;
    }

    /**
     * @param string $uri
     *
     * @return bool whether Miguel answered 2xx (it answers 204 whether or not it had the order)
     */
    public function curlDelete($uri)
    {
        $configuration = $this->getCurrentApiConfiguration();
        if (false == $configuration || false == $configuration['api_enable']) {
            return false;
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_URL => $configuration['url'] . $uri,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $configuration['token'],
                'Accept-Language: ' . $this->getLanguageCode(),
                'User-Agent: ' . $this->getUserAgent(),
            ],
        ]);

        $response = curl_exec($curl);
        $http_status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($curl);
        curl_close($curl);
        if ($http_status >= 200 && $http_status < 300) {
            $this->flushErrorReportsAfterSuccess();

            return true;
        }

        MiguelErrorReporter::reportFailedCall('DELETE', $uri, $http_status, $response, $curl_error);

        return false;
    }

    /**
     * Miguel answered, so send what is buffered — but only in the back office: a front-office request is a
     * customer's (at checkout, the order hook), and the send may take up to MiguelErrorReporter::TIMEOUT seconds.
     * There the cron hook sends it instead.
     */
    private function flushErrorReportsAfterSuccess()
    {
        if ($this->isBackOfficeRequest()) {
            MiguelErrorReporter::flush($this);
        }
    }

    /**
     * Whether this request is the back office's: its index.php defines _PS_ADMIN_DIR_, the front office never does.
     *
     * @return bool
     */
    protected function isBackOfficeRequest()
    {
        return defined('_PS_ADMIN_DIR_');
    }

    public function getCurrentApiConfiguration()
    {
        $api_server = MiguelSettings::getServer();
        $url = MiguelSettings::getServerUrl($api_server);
        $token = MiguelSettings::getServerToken($api_server);

        $configuration = [
            'url' => $url,
            'token' => $token,
            'api_enable' => MiguelSettings::getEnabled(),
        ];

        if ('' == $url || '' == $token) {
            return false;
        }

        return $configuration;
    }

    public function getPrestashopDetails()
    {
        $ps = [];
        $ps['psVersion'] = _PS_VERSION_;
        $ps['moduleVersion'] = $this->version;
        $ps['baseUrl'] = Tools::getShopDomainSsl(true);
        $ps['baseUri'] = __PS_BASE_URI__;
        // Always use the index.php dispatch form (not getModuleLink, which returns the
        // friendly /module/miguel/api URL when rewriting is on) so the endpoints work
        // regardless of the shop's URL-rewriting / friendly-URL configuration.
        // The links are relative to baseUri — the scheme/host is already in baseUrl.
        $endpointBase = $ps['baseUri'] . 'index.php?fc=module&module=miguel&controller=api&resource=';
        $ps['endpoints'] = [
            'orders' => $endpointBase . 'orders',
            'order' => $endpointBase . 'order',
            'products' => $endpointBase . 'products',
            'deliveryMethods' => $endpointBase . 'delivery-methods',
            'orderCreate' => $endpointBase . 'order-create',
            'orderLookup' => $endpointBase . 'order-lookup',
            'orderCancel' => $endpointBase . 'order-cancel',
            'orderStateCallback' => $endpointBase . 'order-state-callback',
            'orderPayment' => $endpointBase . 'order-payment',
        ];

        return $ps;
    }

    /**
     * Boundary for orders Miguel creates in this shop. The dispatcher owns
     * authentication and JSON parsing; the outbound-order service validates and
     * creates the native unpaid PrestaShop order.
     *
     * @param array $payload
     *
     * @return MiguelApiResponse
     */
    public function createOutboundOrder(array $payload)
    {
        try {
            self::$suppressOutboundOrderEmail = true;
            self::$suppressOutboundOrderSync = true;
            try {
                $result = (new MiguelApiOutboundOrderCreator($this))->create(
                    MiguelApiOutboundOrderRequest::fromPayload($payload)
                );
            } finally {
                self::$suppressOutboundOrderEmail = false;
                self::$suppressOutboundOrderSync = false;
            }

            return MiguelApiResponse::success($result, 'order');
        } catch (InvalidArgumentException $exception) {
            return MiguelApiResponse::error(MiguelApiError::invalidPayload($exception->getMessage()));
        } catch (Throwable $exception) {
            if (defined('_LOGGER_')) {
                $this->_logger->logError('Unable to create Miguel outbound order: ' . $exception->getMessage());
            }

            return MiguelApiResponse::error(MiguelApiError::outboundOrderFailed($exception->getMessage()));
        }
    }

    /** Cancels an unpaid order Miguel created, for a checkout Miguel abandoned. */
    public function cancelOutboundOrder(array $payload)
    {
        if (!array_key_exists('order_id', $payload) || filter_var($payload['order_id'], FILTER_VALIDATE_INT) === false) {
            return MiguelApiResponse::error(MiguelApiError::invalidPayload('order_id must be a positive integer'));
        }
        try {
            // The status change is Miguel's own: it must not be sent back to Miguel as an order update.
            self::$suppressOutboundOrderSync = true;
            try {
                return MiguelApiResponse::success((new MiguelApiOrderCancel())->cancel((int) $payload['order_id']), 'cancellation');
            } finally {
                self::$suppressOutboundOrderSync = false;
            }
        } catch (InvalidArgumentException $exception) {
            return MiguelApiResponse::error(MiguelApiError::invalidPayload($exception->getMessage()));
        } catch (Throwable $exception) {
            return MiguelApiResponse::error(MiguelApiError::outboundCancelFailed($exception->getMessage()));
        }
    }

    /**
     * The order Miguel created with an idempotency key, without creating one: Miguel asks this when its create
     * request got no answer, where a repeated create would make the order it wants to know about.
     */
    public function lookupOutboundOrder(string $idempotencyKey)
    {
        try {
            $lookup = (new MiguelApiOutboundOrderCreator($this))->lookup($idempotencyKey);
        } catch (Throwable $exception) {
            return MiguelApiResponse::error(MiguelApiError::outboundOrderFailed($exception->getMessage()));
        }
        if ($lookup === MiguelApiOutboundOrderCreator::LOOKUP_IN_PROGRESS) {
            return MiguelApiResponse::error(MiguelApiError::idempotencyInProgress());
        }
        if ($lookup === null) {
            return MiguelApiResponse::error(MiguelApiError::orderNotFound($idempotencyKey));
        }

        return MiguelApiResponse::success($lookup, 'order');
    }

    public function markOutboundOrderPaid(array $payload, string $idempotencyKey)
    {
        if (!array_key_exists('order_id', $payload) || filter_var($payload['order_id'], FILTER_VALIDATE_INT) === false) {
            return MiguelApiResponse::error(MiguelApiError::invalidPayload('order_id must be a positive integer'));
        }
        try {
            return MiguelApiResponse::success(
                (new MiguelApiOrderPayment())->markPaid((int) $payload['order_id'], $idempotencyKey),
                'payment'
            );
        } catch (InvalidArgumentException $exception) {
            return MiguelApiResponse::error(MiguelApiError::invalidPayload($exception->getMessage()));
        } catch (Throwable $exception) {
            return MiguelApiResponse::error(MiguelApiError::outboundPaymentFailed($exception->getMessage()));
        }
    }

    /**
     * PaymentModule::validateOrder normally sends a confirmation mail. Miguel
     * creates only an unpaid technical order; the mobile checkout owns customer
     * communication, therefore suppress mail for this one request only.
     */
    public function hookActionEmailSendBefore($params)
    {
        return self::$suppressOutboundOrderEmail ? false : true;
    }

    /**
     * Report this shop's details to Miguel (pairing / connect).
     *
     * @param int $timeout seconds; 0 disables the explicit timeout (default)
     *
     * @return string|bool
     */
    public function connectToMiguel($timeout = 0)
    {
        return $this->curlPost('/v2/eshop/prestashop/connect', $this->getPrestashopDetails(), $timeout);
    }

    public function getAllProducts()
    {
        try {
            $context = $this->context;

            $id_shop = (int) Configuration::get('PS_SHOP_DEFAULT');
            $id_lang = (int) Configuration::get('PS_LANG_DEFAULT');
            $id_curr = (int) Configuration::get('PS_CURRENCY_DEFAULT');
            $id_country = (int) Configuration::get('PS_COUNTRY_DEFAULT');

            $context->shop = new Shop($id_shop);
            $context->language = new Language($id_lang);
            $context->currency = Currency::getCurrencyInstance($id_curr);
            $context->country = new Country($id_country);
            $context->shop->id = $id_shop;

            $currencyIso = $context->currency->iso_code;

            if (empty($context->cart->id)) {
                $context->cart = new Cart();
            }
            if (empty($context->customer->id)) {
                $context->customer = new Customer();
            }

            $id_lang = (int) $context->language->id;
            $start = 0;
            $limit = 100000;
            $order_by = 'id_product';
            $order_way = 'DESC';
            $id_category = false;
            $only_active = false;
            $products_context = null;

            $all_products = Product::getProducts($id_lang, $start, $limit, $order_by, $order_way, $id_category, $only_active, $products_context);
            $all_products_ret = [];

            foreach ($all_products as $product_data) {
                $id_product = (int) $product_data['id_product'];
                $product = new Product($id_product, false, $id_lang);

                $combinations = $product->getAttributeCombinations($id_lang);

                if ($combinations) {
                    $comb_array = [];
                    foreach ($combinations as $combination) {
                        $id_product_attribute = (int) $combination['id_product_attribute'];

                        $comb_array[$id_product_attribute]['id_product_attribute'] = $id_product_attribute;
                        $comb_array[$id_product_attribute]['reference'] = $combination['reference'];
                        $comb_array[$id_product_attribute]['attributes'][] = $combination['group_name'] . ': ' . $combination['attribute_name'];
                    }

                    foreach ($comb_array as $id_attr => $comb_data) {
                        $priceWithTax = Product::getPriceStatic(
                            $id_product, true, $id_attr, 6, null, false, true, 1, false, null, null, null,
                            $specific_price_output, true, true, $context
                        );

                        $priceWithoutTax = Product::getPriceStatic(
                            $id_product, false, $id_attr, 6, null, false, true, 1, false, null, null, null,
                            $specific_price_output, true, true, $context
                        );

                        $all_products_ret[] = [
                            'id_product' => $id_product,
                            'id_product_attribute' => $id_attr,
                            'reference' => !empty($comb_data['reference']) ? $comb_data['reference'] : $product_data['reference'],
                            'price' => (float) number_format($priceWithTax, 3, '.', ''),
                            'price_without_tax' => (float) number_format($priceWithoutTax, 3, '.', ''),
                            'tax_rate' => (float) Tax::getProductTaxRate($id_product),
                            'currency' => $currencyIso,
                            'name' => $product_data['name'] . ' (' . implode(', ', $comb_data['attributes']) . ')',
                            'active' => (bool) $product_data['active'],
                        ];
                    }
                } else {
                    $priceWithTax = Product::getPriceStatic(
                        $id_product, true, null, 6, null, false, true, 1, false, null, null, null,
                        $specific_price_output, true, true, $context
                    );

                    $priceWithoutTax = Product::getPriceStatic(
                        $id_product, false, null, 6, null, false, true, 1, false, null, null, null,
                        $specific_price_output, true, true, $context
                    );

                    $all_products_ret[] = [
                        'id_product' => $id_product,
                        'id_product_attribute' => 0,
                        'reference' => $product_data['reference'],
                        'price' => (float) number_format($priceWithTax, 3, '.', ''),
                        'price_without_tax' => (float) number_format($priceWithoutTax, 3, '.', ''),
                        'tax_rate' => (float) Tax::getProductTaxRate($id_product),
                        'currency' => $currencyIso,
                        'name' => $product_data['name'],
                        'active' => (bool) $product_data['active'],
                    ];
                }
            }

            return $all_products_ret;
        } catch (Exception $e) {
            MiguelErrorReporter::report('PRODUCT_EXPORT_FAILED', $e->getMessage());

            return ['error' => $e->getMessage()];
        }
    }

    public function getUpdatedOrders($updated_since)
    {
        $date_upd = date('Y-m-d H:i:s', strtotime($updated_since));

        // A credit slip (partial refund) changes what the customer has without touching the order's date_upd.
        $request = 'SELECT o.`id_order`,
                (SELECT MAX(slip.`date_upd`) FROM `' . _DB_PREFIX_ . 'order_slip` slip
                    WHERE slip.`id_order` = o.`id_order`) AS slip_date_upd,
                EXISTS (
                    SELECT 1 FROM `' . _DB_PREFIX_ . 'miguel_outbound_order` outbound
                    WHERE outbound.`id_order` = o.`id_order`
                ) AS outbound
            FROM `' . _DB_PREFIX_ . 'orders` o
            WHERE o.`date_upd` >= "' . pSQL($date_upd) . '"
            OR EXISTS (
                SELECT 1 FROM `' . _DB_PREFIX_ . 'order_slip` slip
                WHERE slip.`id_order` = o.`id_order` AND slip.`date_upd` >= "' . pSQL($date_upd) . '"
            )';
        $db = Db::getInstance(false);
        $result = $db->executeS($request);

        $updated_orders = [];
        foreach ($result as $key => $order) {
            $params = [
                'id_order' => $order['id_order'],
                'getUpdatedOrders' => true,
                'slip_date_upd' => $order['slip_date_upd'],
            ];

            $order_data = $this->createOrderDetailArray($params);
            // Miguel created its app orders; sending one back would duplicate it. Only its removal, or lines refunded
            // in full, are news to Miguel.
            if ($order_data && $order['outbound'] && !$order_data['deleted'] && [] === $order_data['refunded_products']) {
                continue;
            }
            if ($order_data) {
                // add only real orders (not false values)
                $updated_orders[] = $order_data;
            }
        }

        return $updated_orders;
    }

    private function isMiguelOutboundOrder($orderId)
    {
        return (int) Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'miguel_outbound_order` WHERE `id_order` = ' . (int) $orderId
        ) > 0;
    }

    /**
     * Return active PrestaShop carrier/zone combinations for Miguel's
     * delivery-method catalogue. This is deliberately read-only: Miguel must
     * never change the shop's carrier configuration while synchronising it.
     *
     * Prices and price rules are read from PrestaShop's carrier configuration.
     * Every method includes at least one pricing rule: carriers without a
     * price range receive one open-ended rule using their configured cost.
     *
     * @return array<int,array<string,mixed>>
     */
    public function getDeliveryMethods()
    {
        $id_shop = (int) Configuration::get('PS_SHOP_DEFAULT');
        $id_lang = (int) Configuration::get('PS_LANG_DEFAULT');
        $id_currency = (int) Configuration::get('PS_CURRENCY_DEFAULT');
        $currency = Currency::getCurrencyInstance($id_currency);
        $currencyIso = !empty($currency->iso_code) ? $currency->iso_code : null;

        $sql = 'SELECT c.`id_carrier`, c.`name`, c.`is_free`, c.`shipping_method`,
                    cl.`delay`, cz.`id_zone`, z.`name` AS `zone_name`, MIN(d.`price`) AS `price`
                FROM `' . _DB_PREFIX_ . 'carrier` c
                LEFT JOIN `' . _DB_PREFIX_ . 'carrier_lang` cl
                    ON cl.`id_carrier` = c.`id_carrier` AND cl.`id_lang` = ' . (int) $id_lang . '
                INNER JOIN `' . _DB_PREFIX_ . 'carrier_zone` cz
                    ON cz.`id_carrier` = c.`id_carrier`
                INNER JOIN `' . _DB_PREFIX_ . 'zone` z ON z.`id_zone` = cz.`id_zone`
                LEFT JOIN `' . _DB_PREFIX_ . 'delivery` d
                    ON d.`id_carrier` = c.`id_carrier`
                    AND d.`id_zone` = cz.`id_zone`
                    AND (d.`id_shop` = ' . (int) $id_shop . ' OR d.`id_shop` IS NULL)
                WHERE c.`active` = 1 AND c.`deleted` = 0
                GROUP BY c.`id_carrier`, c.`name`, c.`is_free`, c.`shipping_method`,
                    cl.`delay`, cz.`id_zone`, z.`name`
                ORDER BY c.`position`, c.`id_carrier`, cz.`id_zone`';

        $rows = Db::getInstance((bool) _PS_USE_SQL_SLAVE_)->executeS($sql);
        if (!is_array($rows)) {
            return [];
        }

        $methods = [];
        foreach ($rows as $row) {
            $price = $row['price'];
            $isFree = (bool) $row['is_free'];
            $fallbackCost = $isFree || $price === null ? 0.0 : (float) $price;
            $pricing = $this->getDeliveryPricingRules(
                (int) $row['id_carrier'],
                (int) $row['id_zone'],
                $id_shop,
                $fallbackCost
            );

            $methods[] = [
                'id' => (int) $row['id_carrier'],
                'name' => (string) $row['name'],
                'description' => isset($row['delay']) ? (string) $row['delay'] : null,
                'enabled' => true,
                'currency' => $currencyIso,
                'cost' => (string) $fallbackCost,
                'zone_id' => (int) $row['id_zone'],
                'zone_name' => (string) $row['zone_name'],
                'is_free' => $isFree,
                'pricing_rules' => $pricing['rules'],
                'disable_outside_ranges' => $pricing['disable_outside_ranges'],
            ];
        }

        return $methods;
    }

    /**
     * @return array{rules:array<int,array{from:float,to:?float,cost:float}>,disable_outside_ranges:bool}
     */
    private function getDeliveryPricingRules($id_carrier, $id_zone, $id_shop, $fallbackCost)
    {
        $sql = 'SELECT rp.`delimiter1` AS `from_value`, rp.`delimiter2` AS `to_value`,
                    MIN(d.`price`) AS `price`
                FROM `' . _DB_PREFIX_ . 'range_price` rp
                INNER JOIN `' . _DB_PREFIX_ . 'delivery` d
                    ON d.`id_range_price` = rp.`id_range_price`
                    AND d.`id_carrier` = ' . (int) $id_carrier . '
                    AND d.`id_zone` = ' . (int) $id_zone . '
                    AND (d.`id_shop` = ' . (int) $id_shop . ' OR d.`id_shop` IS NULL)
                WHERE rp.`id_carrier` = ' . (int) $id_carrier . '
                GROUP BY rp.`id_range_price`, rp.`delimiter1`, rp.`delimiter2`
                ORDER BY rp.`delimiter1`';

        $rows = Db::getInstance((bool) _PS_USE_SQL_SLAVE_)->executeS($sql);
        if (!is_array($rows) || count($rows) === 0) {
            return [
                'rules' => [[
                    'from' => 0.0,
                    'to' => null,
                    'cost' => (float) $fallbackCost,
                ]],
                'disable_outside_ranges' => false,
            ];
        }

        $rules = [];
        foreach ($rows as $row) {
            $rules[] = [
                'from' => (float) $row['from_value'],
                'to' => $row['to_value'] === null ? null : (float) $row['to_value'],
                'cost' => (float) $row['price'],
            ];
        }

        return [
            'rules' => $rules,
            'disable_outside_ranges' => true,
        ];
    }

    /**
     * Return the newest order (by id) matching a reference that still has Miguel
     * products, or false when none match / none have Miguel products.
     *
     * @param string $code order reference
     *
     * @return array<string,mixed>|false
     */
    public function getOrderByCode($code)
    {
        $request = 'SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `reference` = "' . pSQL($code) . '" ORDER BY `id_order` DESC';
        $db = Db::getInstance(false);
        $result = $db->executeS($request);

        if (false == $result) {
            return false;
        }

        foreach ($result as $row) {
            $order_data = $this->createOrderDetailArray(['id_order' => $row['id_order'], 'getUpdatedOrders' => true]);
            if ($order_data) {
                return $order_data;
            }
        }

        return false;
    }

    public function logData($data)
    {
        $this->_logger->logDebug($data);
    }

    /* funkce pro změnu stavu objednávky v callbacku */
    public function setOrderStates($callback)
    {
        // $this->_logger->logDebug($callback);

        $order_code = htmlspecialchars($callback['code']);
        $miguel_state = $callback['miguel_state'];
        $condition = 'finished'; // jaký má mít objednávka stav, aby došlo ke změně stavu
        $products = $callback['products'];

        // podmínka, jestli je dokončeno, tato podmínka ošetřuje i stav, kdy není žádný produkt od Miguela - potom je totiž stav: noMiguelProducts
        if ($miguel_state != $condition) {
            return 'waiting for status: ' . $condition;
        }

        // podmínka, jestli jsou vráceny, alespoň nějaké produkty
        if (count($products) < 1) {
            return 'no products';
        }

        // podmínka, jestli jsou zde i produkty jiné, než Miguel
        $miguel_only = 1; // rozhodnout, jestli jsou zde jen miguel produkty
        foreach ($products as $key => $product) {
            if (count($product['formats']) < 1) {
                $miguel_only = 0;
            } // našel jsem apoň jednu položku, která není od Miguela
        }

        $new_state_id = MiguelSettings::getNewStateAutoChange($miguel_only);
        if (false == $new_state_id) {
            return 'auto change not set';
        }

        $request = 'SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `reference` = "' . pSQL($order_code) . '"';
        $db = Db::getInstance(false);
        $result = $db->executeS($request);

        if (count($result) < 1) {
            return 'unknown order id';
        }
        if (count($result) > 1) {
            return 'multiple same order id';
        }
        if (0 == array_key_exists('id_order', $result[0])) {
            return 'error: missing id_order';
        }

        $id_order = $result[0]['id_order'];
        $order = new Order($id_order);
        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->changeIdOrderState($new_state_id, (int) $order->id); // order status=2 Payment Accepted

        return 'state changed';
    }

    public function getAuthorizationHeader()
    {
        $headers = null;
        if (isset($_SERVER['Authorization'])) {
            $headers = trim($_SERVER['Authorization']);
        } elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) { // Nginx or fast CGI
            $headers = trim($_SERVER['HTTP_AUTHORIZATION']);
        } elseif (function_exists('apache_request_headers')) {
            $requestHeaders = apache_request_headers();
            // Server-side fix for bug in old Android versions (a nice side-effect of this fix means we don't care about capitalization for Authorization)
            $requestHeaders = array_combine(array_map('ucwords', array_keys($requestHeaders)), array_values($requestHeaders));
            // print_r($requestHeaders);
            if (isset($requestHeaders['Authorization'])) {
                $headers = trim($requestHeaders['Authorization']);
            }
        }

        return $headers;
    }

    public function getBearerToken()
    {
        $headers = $this->getAuthorizationHeader();
        // HEADER: Get the access token from the header
        if (!empty($headers)) {
            if (preg_match('/Bearer\s(\S+)/i', $headers, $matches)) {
                return $matches[1];
            }
        }

        // Fallback: some proxies strip the Authorization header. Accept the same
        // token via the X-Miguel-Token custom header, which is stripped far less often.
        $customToken = $this->getCustomTokenHeader();
        if (!empty($customToken)) {
            return $customToken;
        }

        return false;
    }

    /**
     * Reads the API token from the X-Miguel-Token custom header. Used as a fallback
     * when a proxy strips the Authorization header.
     *
     * @return string|false
     */
    public function getCustomTokenHeader()
    {
        if (isset($_SERVER['HTTP_X_MIGUEL_TOKEN'])) {
            return trim($_SERVER['HTTP_X_MIGUEL_TOKEN']);
        }

        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $key => $value) {
                if (strtolower($key) === 'x-miguel-token') {
                    return trim($value);
                }
            }
        }

        return false;
    }

    // přidá položku do nastavení účtu
    public function hookDisplayCustomerAccount(array $params)
    {
        $api_configuration = $this->getCurrentApiConfiguration();
        if (false == $api_configuration) {
            return;
        }
        if (0 == $api_configuration['api_enable']) {
            return;
        }

        $this->smarty->assign([
            'url' => $this->context->link->getModuleLink('miguel', 'purchased'),
            'miguelTitlePage' => $this->l('Purchased e-books'),
        ]);

        return $this->fetch('module:miguel/views/templates/hook/displayCustomerAccount.tpl');
    }

    public function getOrderedBooks()
    {
        $orders_prestashop = Order::getCustomerOrders((int) $this->context->customer->id);
        if (count($orders_prestashop) < 1) {
            return ['result' => false, 'debug' => 'no_orders_prestashop'];
        }

        $user_email = $this->context->customer->email;

        $miguel_orders = $this->fetchMiguelOrdersByCode($user_email);
        if (false === $miguel_orders) {
            return ['result' => false, 'debug' => 'get_err'];
        }
        if (count($miguel_orders) < 1) {
            return ['result' => false, 'debug' => 'no_orders_servantes'];
        }

        $orders = [];
        foreach ($orders_prestashop as $order) {
            if (!isset($miguel_orders[$order['reference']])) {
                continue;
            }

            $meta = [
                'id_order' => $order['id_order'],
                'reference' => $order['reference'],
                'date_add' => Tools::displayDate($order['date_add'], $this->context->language->id),
                'order_state' => $order['order_state'],
            ];
            foreach (MiguelApiV2OrderMapper::mapOrderToBooks($miguel_orders[$order['reference']], $meta) as $row) {
                $orders[] = $row;
            }
        }

        return $orders;
    }

    /**
     * Page through GET /v2/orders?userEmail= and collect every returned order,
     * keyed by its code.
     *
     * @param string $user_email
     *
     * @return array<string,array<string,mixed>>|false orders by code, or false
     *                                                 on the first request failure
     */
    private function fetchMiguelOrdersByCode($user_email)
    {
        $orders = [];
        $page = 1;
        $maxPages = 1000;
        for ($i = 0; $i < $maxPages && null !== $page; ++$i) {
            $uri = '/v2/orders?userEmail=' . rawurlencode($user_email) . '&limit=100&page=' . $page;
            $json = $this->curlGet($uri);
            if (false === $json) {
                return $page === 1 ? false : $orders;
            }
            $decoded = json_decode($json, true);
            if (!is_array($decoded)) {
                MiguelErrorReporter::reportBadResponse('GET', $uri, $json, 'The orders list is not a JSON object');

                return $page === 1 ? false : $orders;
            }
            if (!isset($decoded['data']) || !is_array($decoded['data'])) {
                MiguelErrorReporter::reportBadResponse('GET', $uri, $json, 'data is missing or not a list');
            }
            $orders += MiguelApiV2OrderMapper::indexByCode($decoded);
            $next = MiguelApiV2OrderMapper::nextPage($decoded);
            // Guard against a non-advancing cursor (backend bug) that would loop forever.
            if (null !== $next && $next <= $page) {
                break;
            }
            $page = $next;
        }

        return $orders;
    }

    /**
     * @return true|MiguelApiResponse
     */
    public function validateApiAccess()
    {
        $configuration = $this->getCurrentApiConfiguration();
        $token = $this->getBearerToken();

        if (false == $token) {
            return MiguelApiResponse::error(MiguelApiError::apiKeyNotSet(['headers' => getallheaders()]));
        } elseif (false == $configuration) {
            return MiguelApiResponse::error(MiguelApiError::configurationNotSet());
        } elseif (0 == $configuration['api_enable']) {
            return MiguelApiResponse::error(MiguelApiError::moduleDisabled());
        } elseif (1 == $configuration['api_enable']) {
            if ($configuration['token'] == $token) {
                return true;
            }

            return MiguelApiResponse::error(MiguelApiError::apiKeyInvalid());
        }

        return MiguelApiResponse::error(MiguelApiError::unknownError());
    }

    /**
     * Alias to Tools::file_get_contents (for easier testing)
     *
     * @param string $url
     *
     * @return string|false
     */
    public function readFileContent($url)
    {
        return Tools::file_get_contents($url);
    }

    /**
     * Get the user agent for the request
     *
     * @return string
     */
    public function getUserAgent()
    {
        return 'MiguelForPrestashop/' . $this->version . '; Prestashop/' . _PS_VERSION_ . '; PHP/' . phpversion() . '; ' . Tools::getShopDomainSsl(true);
    }

    /**
     * @param int|false $lang_id
     *
     * @return string|false
     */
    private function getLanguageCode($lang_id = false)
    {
        if ($lang_id == false) {
            $lang_id = $this->context->language->id;
        }

        $language = new Language($lang_id);
        if (false == Validate::isLoadedObject($language)) {
            if (defined('_LOGGER_')) {
                $this->_logger->logDebug('getLanguageCode: Cannot create new Language: ' . $lang_id);
            }

            return false;
        }

        return $language->iso_code;
    }
}
