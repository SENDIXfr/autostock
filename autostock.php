<?php

use Autostock\StockSynchronizer;

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/src/StockSynchronizer.php';

class Autostock extends Module
{
    const CONFIG_AUTO_REACTIVATE = 'AUTOSTOCK_AUTO_REACTIVATE';
    const CONFIG_THRESHOLD = 'AUTOSTOCK_THRESHOLD';
    const CONFIG_TOKEN = 'AUTOSTOCK_CRON_TOKEN';
    const TRANSLATION_DOMAIN = 'Modules.Autostock.Admin';

    /** @var bool */
    private static $synchronizationRunning = false;

    public function __construct()
    {
        $this->name = 'autostock';
        $this->tab = 'administration';
        $this->version = '2.4.0';
        $this->author = 'SENDIX';
        $this->need_instance = 0;
        $this->is_configurable = 1;
        $this->controllers = ['cron', 'webcron'];
        $this->ps_versions_compliancy = [
            'min' => '8.0.0',
            'max' => '9.2.99',
        ];
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->trans('autostock', [], self::TRANSLATION_DOMAIN);
        $this->description = $this->trans(
            'Automatically disables out-of-stock products and optionally reactivates them when stock returns.',
            [],
            self::TRANSLATION_DOMAIN
        );
        $this->confirmUninstall = $this->trans(
            'Uninstall autostock and remove its tracking data? Products disabled by the module will remain disabled.',
            [],
            self::TRANSLATION_DOMAIN
        );
    }

    public function install()
    {
        if (!parent::install()) {
            return false;
        }

        $installed = $this->installDatabase()
            && $this->installConfiguration()
            && $this->registerHook('actionCronJob')
            && $this->registerHook('actionProductUpdate')
            && $this->registerHook('actionFrontControllerInitAfter');

        if (!$installed) {
            $this->uninstallDatabase();
            Configuration::deleteByName(self::CONFIG_AUTO_REACTIVATE);
            Configuration::deleteByName(self::CONFIG_THRESHOLD);
            Configuration::deleteByName(self::CONFIG_TOKEN);
            parent::uninstall();
        }

        return $installed;
    }

    public function uninstall()
    {
        $result = $this->uninstallDatabase();

        $result = Configuration::deleteByName(self::CONFIG_AUTO_REACTIVATE) && $result;
        $result = Configuration::deleteByName(self::CONFIG_THRESHOLD) && $result;
        $result = Configuration::deleteByName(self::CONFIG_TOKEN) && $result;

        return parent::uninstall() && $result;
    }

    public function getContent()
    {
        $output = '';

        if (!$this->canConfigure()) {
            return $this->displayError(
                $this->trans('Invalid request or insufficient permissions.', [], self::TRANSLATION_DOMAIN)
            );
        }

        $isAction = Tools::isSubmit('submitAutostockSettings')
            || Tools::isSubmit('submitAutostockRun')
            || Tools::isSubmit('submitAutostockPreview')
            || Tools::isSubmit('submitAutostockToken');

        if ($isAction && !$this->isValidConfigurationRequest()) {
            return $this->displayError(
                $this->trans('Invalid request or insufficient permissions.', [], self::TRANSLATION_DOMAIN)
            ) . $this->renderConfigurationForm() . $this->renderCronPanel();
        }

        if (Tools::isSubmit('submitAutostockSettings')) {
            $output .= $this->processSettings();
        }

        if (Tools::isSubmit('submitAutostockPreview')) {
            $output .= $this->processManualRun(true);
        } elseif (Tools::isSubmit('submitAutostockRun')) {
            $output .= $this->processManualRun(false);
        }

        if (Tools::isSubmit('submitAutostockToken')) {
            if (!$this->context->employee->isSuperAdmin()) {
                $output .= $this->displayError(
                    $this->trans('Only super administrators can manage the global cron token.', [], self::TRANSLATION_DOMAIN)
                );
            } elseif (Configuration::updateGlobalValue(self::CONFIG_TOKEN, $this->generateToken())) {
                $output .= $this->displayConfirmation(
                    $this->trans('The cron token has been regenerated.', [], self::TRANSLATION_DOMAIN)
                );
            } else {
                $output .= $this->displayError(
                    $this->trans('The cron token could not be regenerated.', [], self::TRANSLATION_DOMAIN)
                );
            }
        }

        return $output . $this->renderConfigurationForm() . $this->renderCronPanel();
    }

    /**
     * Compatibility with the official Cron tasks manager module.
     *
     * @param array<string, mixed> $params
     *
     * @return bool
     */
    public function hookActionCronJob($params = [])
    {
        try {
            $this->runForContextShops();

            return true;
        } catch (Throwable $exception) {
            PrestaShopLogger::addLog(
                '[autostock] ' . $exception->getMessage(),
                3,
                null,
                'Module',
                (int) $this->id,
                true
            );

            return false;
        }
    }

    /**
     * Default schedule used by the legacy Cron tasks manager: every day at 05:00.
     *
     * @return array{hour: int, day: int, month: int, day_of_week: int}
     */
    public function getCronFrequency()
    {
        return [
            'hour' => 5,
            'day' => -1,
            'month' => -1,
            'day_of_week' => -1,
        ];
    }

    /**
     * A manual product save takes precedence over the module's previous action.
     *
     * @param array<string, mixed> $params
     */
    public function hookActionProductUpdate($params)
    {
        if (self::$synchronizationRunning || empty($params['id_product'])) {
            return;
        }

        $idProduct = (int) $params['id_product'];

        foreach ($this->getContextShopIds() as $idShop) {
            Db::getInstance()->delete(
                'autostock_disabled',
                '`id_product` = ' . $idProduct . ' AND `id_shop` = ' . (int) $idShop
            );
        }
    }

    /**
     * Runs inside ProductController::init(), before the native disabled-product
     * redirect/404. Maintenance and country restrictions have already run.
     */
    public function hookActionFrontControllerInitAfter($params)
    {
        $controller = isset($params['controller']) ? $params['controller'] : null;
        if (!$controller instanceof ProductController
            || !empty($controller->ajax)
            || !in_array(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '', ['GET', 'HEAD'], true)
            || Tools::getValue('preview') == '1') {
            return;
        }

        $idProduct = Tools::getValue('id_product');
        if (!is_scalar($idProduct) || filter_var($idProduct, FILTER_VALIDATE_INT) === false
            || (int) $idProduct <= 0 || !Validate::isLoadedObject($this->context->shop)) {
            return;
        }

        // Use the primary connection without SQL caching: a restocked product
        // must immediately fall back to the normal product controller.
        $tracked = Db::getInstance()->getValue(
            'SELECT tracked.`id_product`
            FROM `' . _DB_PREFIX_ . 'autostock_disabled` tracked
            INNER JOIN `' . _DB_PREFIX_ . 'product_shop` shop_product
                ON shop_product.`id_product` = tracked.`id_product` AND shop_product.`id_shop` = tracked.`id_shop`
            INNER JOIN `' . _DB_PREFIX_ . 'product` product ON product.`id_product` = tracked.`id_product`
            WHERE tracked.`id_product` = ' . (int) $idProduct . '
                AND tracked.`id_shop` = ' . (int) $this->context->shop->id . ' AND shop_product.`active` = 0',
            false
        );

        if (!$tracked || !Product::checkAccessStatic(
            (int) $idProduct,
            isset($this->context->customer->id) ? (int) $this->context->customer->id : 0
        )) {
            return;
        }

        $this->displayUnavailableProduct();
    }

    protected function displayUnavailableProduct()
    {
        // Standalone response: the theme and product data are not initialized
        // at this point. Do not add noindex to a temporary error page.
        $language = $this->context->language->iso_code;
        $title = $this->trans('This product is temporarily unavailable.', [], 'Modules.Autostock.Shop');
        $message = $this->trans('It is currently out of stock. Please check again later.', [], 'Modules.Autostock.Shop');
        $homeLabel = $this->trans('Return to the shop', [], 'Modules.Autostock.Shop');
        $homeUrl = $this->context->link->getPageLink(
            'index', null, (int) $this->context->language->id, null, false, (int) $this->context->shop->id
        );

        http_response_code(503);
        header('Retry-After: 3600');
        header('Cache-Control: private, no-store, max-age=0');
        header('Content-Type: text/html; charset=utf-8');

        if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            require __DIR__ . '/views/templates/front/unavailable.php';
        }
        exit;
    }

    /**
     * Public entry point used by the secured front controller.
     *
     * @return array{disabled: int, enabled: int}
     */
    public function runSynchronization($idShop)
    {
        return $this->synchronizeShop($idShop, false);
    }

    private function synchronizeShop($idShop, $preview)
    {
        $idShop = (int) $idShop;
        $shop = new Shop($idShop);

        if (!Validate::isLoadedObject($shop) || !$shop->active || $shop->deleted) {
            throw new InvalidArgumentException('The requested shop does not exist or is disabled.');
        }

        if (!Db::getInstance()->getValue(
            'SELECT `id_module` FROM `' . _DB_PREFIX_ . 'module_shop`
            WHERE `id_module` = ' . (int) $this->id . ' AND `id_shop` = ' . $idShop,
            false
        )) {
            throw new InvalidArgumentException('The module is not enabled for the requested shop.');
        }

        $idShopGroup = (int) $shop->id_shop_group;
        $threshold = (int) Configuration::get(self::CONFIG_THRESHOLD, null, $idShopGroup, $idShop, 0);
        $autoReactivate = (bool) Configuration::get(
            self::CONFIG_AUTO_REACTIVATE,
            null,
            $idShopGroup,
            $idShop,
            true
        );
        $synchronizer = new StockSynchronizer(Db::getInstance(), _DB_PREFIX_, $threshold);

        if ($preview) {
            return $synchronizer->preview($idShop, $autoReactivate);
        }

        self::$synchronizationRunning = true;

        try {
            $result = $synchronizer->synchronize($idShop, $autoReactivate);

            if ($result['disabled'] || $result['enabled']) {
                Cache::clean('objectmodel_Product_*');
                Product::resetStaticCache();
            }

            return $result;
        } finally {
            self::$synchronizationRunning = false;
        }
    }

    private function installDatabase()
    {
        $sql = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'autostock_disabled` (
            `id_product` INT UNSIGNED NOT NULL,
            `id_shop` INT UNSIGNED NOT NULL,
            `date_add` DATETIME NOT NULL,
            PRIMARY KEY (`id_product`, `id_shop`),
            KEY `idx_autostock_shop` (`id_shop`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        return Db::getInstance()->execute($sql);
    }

    private function uninstallDatabase()
    {
        return Db::getInstance()->execute(
            'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'autostock_disabled`'
        );
    }

    private function installConfiguration()
    {
        $token = (string) Configuration::getGlobalValue(self::CONFIG_TOKEN);

        if ($token === '') {
            $token = $this->generateToken();
        }

        return Configuration::updateGlobalValue(self::CONFIG_AUTO_REACTIVATE, 1)
            && Configuration::updateGlobalValue(self::CONFIG_THRESHOLD, 0)
            && Configuration::updateGlobalValue(self::CONFIG_TOKEN, $token);
    }

    private function isValidConfigurationRequest()
    {
        $token = Tools::getValue('autostock_token');

        return isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST'
            && is_string($token)
            && hash_equals(Tools::getAdminTokenLite('AdminModules'), $token);
    }

    private function canConfigure()
    {
        return $this->context->employee && $this->context->employee->isLoggedBack()
            && $this->getPermission('configure');
    }

    private function processSettings()
    {
        $threshold = Tools::getValue(self::CONFIG_THRESHOLD);

        if (!is_scalar($threshold) || filter_var($threshold, FILTER_VALIDATE_INT) === false
            || (int) $threshold < -1000000 || (int) $threshold > 1000000) {
            return $this->displayError(
                $this->trans(
                    'The stock threshold must be an integer between -1,000,000 and 1,000,000.',
                    [],
                    self::TRANSLATION_DOMAIN
                )
            );
        }

        $updated = Configuration::updateValue(self::CONFIG_THRESHOLD, (int) $threshold)
            && Configuration::updateValue(
                self::CONFIG_AUTO_REACTIVATE,
                (int) (bool) Tools::getValue(self::CONFIG_AUTO_REACTIVATE)
            );

        if (!$updated) {
            return $this->displayError(
                $this->trans('The settings could not be saved.', [], self::TRANSLATION_DOMAIN)
            );
        }

        return $this->displayConfirmation(
            $this->trans('The settings have been saved.', [], self::TRANSLATION_DOMAIN)
        );
    }

    private function processManualRun($preview)
    {
        try {
            $result = $this->runForContextShops($preview);
            $counts = [
                '%disabled%' => $result['disabled'],
                '%enabled%' => $result['enabled'],
            ];

            if ($preview) {
                return $this->displayInformation($this->trans(
                    'Preview using saved settings: %disabled% product(s) would be disabled and %enabled% enabled. No products were changed.',
                    $counts,
                    self::TRANSLATION_DOMAIN
                ));
            }

            return $this->displayConfirmation(
                $this->trans(
                    'Synchronization completed: %disabled% product(s) disabled, %enabled% product(s) enabled.',
                    $counts,
                    self::TRANSLATION_DOMAIN
                )
            );
        } catch (Throwable $exception) {
            PrestaShopLogger::addLog('[autostock] ' . $exception->getMessage(), 3);

            return $this->displayError(
                $this->trans(
                    'Synchronization failed. See the PrestaShop logs for details.',
                    [],
                    self::TRANSLATION_DOMAIN
                )
            );
        }
    }

    /**
     * @return array{disabled: int, enabled: int}
     */
    private function runForContextShops($preview = false)
    {
        $totals = ['disabled' => 0, 'enabled' => 0];

        foreach ($this->getRunnableShopIds() as $idShop) {
            $result = $this->synchronizeShop($idShop, $preview);
            $totals['disabled'] += $result['disabled'];
            $totals['enabled'] += $result['enabled'];
        }

        return $totals;
    }

    /**
     * @return int[]
     */
    private function getContextShopIds()
    {
        $shopIds = array_map('intval', (array) Shop::getContextListShopID());

        if (!$shopIds && Validate::isLoadedObject($this->context->shop)) {
            $shopIds[] = (int) $this->context->shop->id;
        }

        return array_values(array_unique(array_filter($shopIds)));
    }

    /** @return int[] Active context shops where the module is enabled. */
    private function getRunnableShopIds()
    {
        $rows = Db::getInstance()->executeS(
            'SELECT module_shop.`id_shop`
            FROM `' . _DB_PREFIX_ . 'module_shop` module_shop
            INNER JOIN `' . _DB_PREFIX_ . 'shop` shop ON shop.`id_shop` = module_shop.`id_shop`
            WHERE module_shop.`id_module` = ' . (int) $this->id . ' AND shop.`active` = 1 AND shop.`deleted` = 0'
        );

        if ($rows === false) {
            throw new RuntimeException('Unable to load shops enabled for stock synchronization.');
        }

        return array_values(array_intersect($this->getContextShopIds(), array_map('intval', array_column($rows, 'id_shop'))));
    }

    private function renderConfigurationForm()
    {
        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitAutostockSettings';
        $helper->currentIndex = $this->context->link->getAdminLink(
            'AdminModules',
            false,
            [],
            ['configure' => $this->name]
        );
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = [
            'fields_value' => [
                'autostock_token' => Tools::getAdminTokenLite('AdminModules'),
                self::CONFIG_THRESHOLD => (int) Configuration::get(self::CONFIG_THRESHOLD, null, null, null, 0),
                self::CONFIG_AUTO_REACTIVATE => (int) Configuration::get(
                    self::CONFIG_AUTO_REACTIVATE,
                    null,
                    null,
                    null,
                    true
                ),
            ],
        ];

        return $helper->generateForm([[
            'form' => [
                'legend' => [
                    'title' => $this->trans('Stock synchronization', [], self::TRANSLATION_DOMAIN),
                    'icon' => 'icon-refresh',
                ],
                'input' => [
                    ['type' => 'hidden', 'name' => 'autostock_token'],
                    [
                        'type' => 'text',
                        'label' => $this->trans('Stock threshold', [], self::TRANSLATION_DOMAIN),
                        'name' => self::CONFIG_THRESHOLD,
                        'class' => 'fixed-width-sm',
                        'desc' => $this->trans(
                            'Products with an aggregate quantity at or below this value are disabled.',
                            [],
                            self::TRANSLATION_DOMAIN
                        ),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->trans('Automatic reactivation', [], self::TRANSLATION_DOMAIN),
                        'name' => self::CONFIG_AUTO_REACTIVATE,
                        'is_bool' => true,
                        'values' => [
                            [
                                'id' => 'auto_reactivate_on',
                                'value' => 1,
                                'label' => $this->trans('Enabled', [], self::TRANSLATION_DOMAIN),
                            ],
                            [
                                'id' => 'auto_reactivate_off',
                                'value' => 0,
                                'label' => $this->trans('Disabled', [], self::TRANSLATION_DOMAIN),
                            ],
                        ],
                        'desc' => $this->trans(
                            'Only products previously disabled by this module are reactivated.',
                            [],
                            self::TRANSLATION_DOMAIN
                        ),
                    ],
                ],
                'submit' => [
                    'title' => $this->trans('Save', [], self::TRANSLATION_DOMAIN),
                    'class' => 'btn btn-default pull-right',
                ],
            ],
        ]]);
    }

    private function renderCronPanel()
    {
        $urls = [];
        $canManageToken = $this->context->employee->isSuperAdmin();
        $shopIds = $canManageToken ? $this->getRunnableShopIds() : [];
        $token = $shopIds ? (string) Configuration::getGlobalValue(self::CONFIG_TOKEN) : '';

        foreach ($shopIds as $idShop) {
            $shop = new Shop($idShop);
            $idLang = (int) Configuration::get('PS_LANG_DEFAULT', null, (int) $shop->id_shop_group, $idShop);
            $url = $this->context->link->getModuleLink(
                $this->name,
                'cron',
                ['token' => $token, 'id_shop' => $idShop],
                true,
                $idLang,
                $idShop
            );
            $webcronUrl = $this->context->link->getModuleLink(
                $this->name,
                'webcron',
                ['token' => $token, 'id_shop' => $idShop],
                true,
                $idLang,
                $idShop
            );
            $urls[] = '<li class="form-group"><strong>' . Tools::safeOutput($shop->name) . '</strong><br>'
                . '<label for="autostock-webcron-' . $idShop . '">'
                . Tools::safeOutput($this->trans('Webcron URL', [], self::TRANSLATION_DOMAIN)) . '</label>'
                . '<input type="text" id="autostock-webcron-' . $idShop . '" class="form-control"'
                . ' readonly="readonly" spellcheck="false" value="' . Tools::safeOutput($webcronUrl) . '">'
                . '<p class="help-block">'
                . Tools::safeOutput($this->trans('Server cron URL', [], self::TRANSLATION_DOMAIN)) . ': <code>'
                . Tools::safeOutput($url) . '</code></p></li>';
        }

        $action = $this->context->link->getAdminLink(
            'AdminModules',
            true,
            [],
            ['configure' => $this->name]
        );

        $cronDetails = $canManageToken
            ? '<p>' . Tools::safeOutput($this->trans(
                'Copy each shop URL into your webcron service and select the GET method. Set the schedule in that service, for example daily at 05:00.',
                [],
                self::TRANSLATION_DOMAIN
            )) . '</p>'
            . '<p>' . Tools::safeOutput($this->trans(
                'Keep these URLs secret. Regenerating the token invalidates both cron and webcron URLs.',
                [],
                self::TRANSLATION_DOMAIN
            )) . '</p>'
            . '<ul>' . implode('', $urls) . '</ul>'
            : '<p>' . Tools::safeOutput($this->trans(
                'Only super administrators can manage the global cron token.',
                [],
                self::TRANSLATION_DOMAIN
            )) . '</p>';

        $rotateButton = $canManageToken
            ? '<button type="submit" name="submitAutostockToken" class="btn btn-default">'
                . '<i class="icon-refresh"></i> '
                . Tools::safeOutput($this->trans('Regenerate token', [], self::TRANSLATION_DOMAIN)) . '</button>'
            : '';

        return '<div class="panel">'
            . '<h3><i class="icon-time"></i> '
            . Tools::safeOutput($this->trans('Cron and webcron', [], self::TRANSLATION_DOMAIN)) . '</h3>'
            . $cronDetails
            . '<form method="post" action="' . Tools::safeOutput($action) . '" class="form-inline">'
            . '<input type="hidden" name="autostock_token" value="'
            . Tools::safeOutput(Tools::getAdminTokenLite('AdminModules')) . '">'
            . '<button type="submit" name="submitAutostockPreview" class="btn btn-default">'
            . Tools::safeOutput($this->trans('Preview changes', [], self::TRANSLATION_DOMAIN)) . '</button> '
            . '<button type="submit" name="submitAutostockRun" class="btn btn-primary">'
            . '<i class="icon-play"></i> '
            . Tools::safeOutput($this->trans('Run now', [], self::TRANSLATION_DOMAIN)) . '</button> '
            . $rotateButton
            . '</form></div>';
    }

    private function generateToken()
    {
        return bin2hex(random_bytes(32));
    }
}
