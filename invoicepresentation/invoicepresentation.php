<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class InvoicePresentation extends Module
{
    public const TTC = 'INVOICEPRESENTATION_TTC';
    public const VAT = 'INVOICEPRESENTATION_VAT';
    public const IDENTIFIERS = 'INVOICEPRESENTATION_IDENTIFIERS';

    public function __construct()
    {
        $this->name = 'invoicepresentation';
        $this->tab = 'billing_invoicing';
        $this->version = '1.0.6';
        $this->author = 'Hervé D';
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '9.2.0', 'max' => _PS_VERSION_];
        parent::__construct();
        $this->displayName = 'Présentation des factures';
        $this->description = 'Configure les prix TTC et les identifiants professionnels sur les factures PDF.';
    }

    private const EXEMPTIONS = [
        'eu' => 'Exonération de TVA — article 262 ter, I du CGI',
        'drom' => 'Exonération de TVA — article 294 du CGI',
        'export' => 'Exonération de TVA — article 262, I, 1° du CGI',
    ];

    public function install()
    {
        if (!parent::install()) {
            return false;
        }
        if ($this->installExemptionStorage() && $this->installExemptionTab()) {
            return true;
        }

        parent::uninstall();

        return false;
    }

    public function installExemptionTab(): bool
    {
        $className = 'AdminInvoicePresentationExemptions';
        if (Tab::getIdFromClassName($className)) {
            return true;
        }

        $parentId = (int) Tab::getIdFromClassName('AdminParentOrders');
        if (!$parentId) {
            return false;
        }

        $tab = new Tab();
        $tab->class_name = $className;
        $tab->module = $this->name;
        $tab->id_parent = $parentId;
        $tab->active = true;
        foreach (Language::getLanguages(false) as $language) {
            $tab->name[(int) $language['id_lang']] = 'Exos de TVA';
        }

        return $tab->add();
    }

    public function installExemptionStorage(): bool
    {
        return Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'invoicepresentation_exemption` (
                id_order_invoice INT UNSIGNED NOT NULL,
                id_shop INT UNSIGNED NOT NULL,
                regime VARCHAR(8) NOT NULL,
                customer_vat VARCHAR(64) NOT NULL,
                seller_vat VARCHAR(64) NOT NULL,
                id_employee INT UNSIGNED NOT NULL,
                date_add DATETIME NOT NULL,
                PRIMARY KEY (id_order_invoice)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        ) && $this->registerHook('actionGetPdfTemplateObject');
    }

    public function hookActionGetPdfTemplateObject(array $params): void
    {
        $invoice = $params['object'] ?? null;
        $smarty = $params['smarty'] ?? null;
        if (($params['template'] ?? '') !== PDF::TEMPLATE_INVOICE || !$invoice instanceof OrderInvoice || !$smarty instanceof Smarty) {
            return;
        }

        $snapshot = Db::getInstance()->getRow(
            'SELECT regime, customer_vat, seller_vat FROM `' . _DB_PREFIX_ . 'invoicepresentation_exemption`
             WHERE id_order_invoice = ' . (int) $invoice->id
        );
        $regime = $snapshot['regime'] ?? '';
        $smarty->assign([
            'invoicepresentation_exemption' => self::EXEMPTIONS[$regime] ?? '',
            'invoicepresentation_exempt_customer_vat' => isset(self::EXEMPTIONS[$regime]) ? $snapshot['customer_vat'] : '',
            'invoicepresentation_exempt_seller_vat' => $regime === 'eu' ? $snapshot['seller_vat'] : '',
        ]);
    }

    private function getDeliveryRegime(Address $address): ?string
    {
        $country = strtoupper((string) Country::getIsoById((int) $address->id_country));
        if ($country === 'FR') {
            $postalCode = trim((string) $address->postcode);
            if (in_array($postalCode, ['97133', '97150'], true)) {
                return 'export';
            }
            $prefix = substr($postalCode, 0, 3);
            return match ($prefix) {
                '971', '972', '973', '974', '976' => 'drom',
                '975', '977', '978', '984', '986', '987', '988' => 'export',
                default => null,
            };
        }
        if (in_array($country, ['GP', 'MQ', 'GF', 'RE', 'YT'], true)) {
            return 'drom';
        }
        if (in_array($country, explode(' ', 'AT BE BG CY CZ DE DK EE ES FI GR HR HU IE IT LT LU LV MT NL PL PT RO SE SI SK'), true)) {
            return 'eu';
        }

        return $country !== '' && $country !== 'MC' ? 'export' : null;
    }

    private function saveExemption(): void
    {
        $orderId = $_POST['exemption_order'] ?? '';
        $invoiceNumber = $_POST['exemption_invoice_number'] ?? '';
        $regime = $_POST['exemption_regime'] ?? '';
        $seller = $_POST['exemption_seller_vat'] ?? '';
        if (!is_string($orderId) || !ctype_digit($orderId)
            || !is_string($invoiceNumber) || !ctype_digit($invoiceNumber) || (int) $invoiceNumber <= 0
            || !is_string($regime) || !isset(self::EXEMPTIONS[$regime])
            || !is_string($seller) || ($_POST['exemption_confirmed'] ?? '') !== '1'
        ) {
            throw new RuntimeException('Renseignez la commande, la facture et le motif validé.');
        }

        $order = new Order((int) $orderId);
        if (!Validate::isLoadedObject($order) || !in_array((int) $order->id_shop, array_map('intval', Shop::getContextListShopID()), true)) {
            throw new RuntimeException('Commande introuvable dans le contexte boutique actuel.');
        }
        $billing = new Address((int) $order->id_address_invoice);
        $delivery = new Address((int) $order->id_address_delivery);
        $vat = trim((string) $billing->vat_number);
        if ($order->isVirtual() || !Validate::isLoadedObject($billing) || !Validate::isLoadedObject($delivery)
            || $vat === '' || strlen($vat) > 64 || $this->getDeliveryRegime($delivery) !== $regime
        ) {
            throw new RuntimeException('Le numéro de TVA client ou la destination ne correspond pas au motif choisi.');
        }

        $invoiceId = (int) Db::getInstance()->getValue(
            'SELECT id_order_invoice FROM `' . _DB_PREFIX_ . 'order_invoice`
             WHERE id_order = ' . (int) $order->id . ' AND number = ' . (int) $invoiceNumber
        );
        $invoice = new OrderInvoice($invoiceId);
        if (!$invoiceId || !Validate::isLoadedObject($invoice)
            || abs((float) $invoice->total_paid_tax_incl - (float) $invoice->total_paid_tax_excl) >= 0.000001
        ) {
            throw new RuntimeException('La facture doit exister et avoir été émise sans TVA.');
        }

        $seller = strtoupper((string) preg_replace('/\s+/', '', $seller));
        if ($regime === 'eu' && !preg_match('/^FR[A-Z0-9]{2}[0-9]{9}$/D', $seller)) {
            throw new RuntimeException('Pour une livraison intracommunautaire, renseignez le numéro de TVA français du vendeur.');
        }
        $db = Db::getInstance();
        if ($db->getValue('SELECT id_order_invoice FROM `' . _DB_PREFIX_ . 'invoicepresentation_exemption` WHERE id_order_invoice = ' . $invoiceId)) {
            throw new RuntimeException('Un motif est déjà enregistré pour cette facture.');
        }

        if (!$db->insert('invoicepresentation_exemption', [
            'id_order_invoice' => $invoiceId,
            'id_shop' => (int) $order->id_shop,
            'regime' => pSQL($regime),
            'customer_vat' => pSQL($vat),
            'seller_vat' => $regime === 'eu' ? pSQL($seller) : '',
            'id_employee' => (int) $this->context->employee->id,
            'date_add' => date('Y-m-d H:i:s'),
        ])) {
            throw new RuntimeException('Impossible d’enregistrer le motif de la facture.');
        }
    }

    private function renderExemptionForm(string $url, string $token, array $values): string
    {
        $order = $values['exemption_order'] ?? '';
        $invoice = $values['exemption_invoice_number'] ?? '';
        $sellerVat = $values['exemption_seller_vat'] ?? '';
        $regime = $values['exemption_regime'] ?? '';
        $confirmed = ($values['exemption_confirmed'] ?? '') === '1';

        return '<form id="invoicepresentation-exemptions" class="panel" method="post" action="' . Tools::safeOutput($url . '#invoicepresentation-exemptions') . '">
            <h3>Facture exonérée hors métropole</h3>
            <p>Pour une facture déjà émise sans TVA et avec un numéro de TVA client renseigné. Le motif et les numéros sont conservés avec la facture.</p>
            <input type="hidden" name="invoicepresentation_token" value="' . Tools::safeOutput($token) . '">
            <div class="form-group">
                <label for="exemption-order">ID de la commande</label>
                <input class="form-control fixed-width-lg" type="number" min="1" required id="exemption-order" name="exemption_order" value="' . Tools::safeOutput($order) . '">
            </div>
            <div class="form-group">
                <label for="exemption-invoice">Numéro de facture, chiffres sans préfixe</label>
                <input class="form-control fixed-width-lg" type="number" min="1" required id="exemption-invoice" name="exemption_invoice_number" value="' . Tools::safeOutput($invoice) . '">
            </div>
            <div class="form-group">
                <label for="exemption-regime">Motif de l’exonération</label>
                <select class="form-control" id="exemption-regime" name="exemption_regime" required>
                    <option value="">Choisir un motif</option>
                    <option value="eu"' . ($regime === 'eu' ? ' selected' : '') . '>Livraison intracommunautaire</option>
                    <option value="drom"' . ($regime === 'drom' ? ' selected' : '') . '>Expédition vers un DROM</option>
                    <option value="export"' . ($regime === 'export' ? ' selected' : '') . '>Exportation par le vendeur ou pour son compte</option>
                </select>
            </div>
            <div class="form-group">
                <label for="exemption-seller-vat">Numéro de TVA du vendeur, requis pour une livraison intracommunautaire</label>
                <input class="form-control fixed-width-lg" id="exemption-seller-vat" name="exemption_seller_vat" maxlength="64" value="' . Tools::safeOutput($sellerVat) . '">
            </div>
            <div class="checkbox">
                <label><input type="checkbox" name="exemption_confirmed" value="1" required' . ($confirmed ? ' checked' : '') . '> Je confirme le motif fiscal, le justificatif d’expédition et, pour une livraison intracommunautaire, la validité du numéro de TVA du client.</label>
            </div>
            <button type="submit" class="btn btn-primary" name="save_invoicepresentation_exemption" value="1">Enregistrer le motif pour cette facture</button>
        </form>';
    }

    public function uninstall()
    {
        return parent::uninstall()
            && Configuration::deleteByName(self::TTC)
            && Configuration::deleteByName(self::VAT)
            && Configuration::deleteByName(self::IDENTIFIERS);
    }

    public function getContent()
    {
        $token = hash_hmac('sha256', $this->name . ':' . (int) $this->context->employee->id, _COOKIE_KEY_);
        $feedback = '';
        $exemptionValues = [];

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['save_invoicepresentation'])) {
            $provided = $_POST['invoicepresentation_token'] ?? null;
            $ttc = $_POST[self::TTC] ?? null;
            $vat = $_POST[self::VAT] ?? null;
            $identifiers = $_POST[self::IDENTIFIERS] ?? null;
            if (!is_string($provided) || !hash_equals($token, $provided)) {
                $feedback = $this->displayError('La session a expiré. Rechargez la page.');
            } elseif (!in_array($ttc, ['0', '1'], true) || !in_array($vat, ['0', '1'], true)
                || !in_array($identifiers, ['0', '1'], true)) {
                $feedback = $this->displayError('Choisissez Oui ou Non pour chaque réglage.');
            } elseif (Configuration::updateValue(self::TTC, (int) $ttc)
                && Configuration::updateValue(self::VAT, (int) $vat)
                && Configuration::updateValue(self::IDENTIFIERS, (int) $identifiers)
            ) {
                $feedback = $this->displayConfirmation('Réglages enregistrés.');
            } else {
                $feedback = $this->displayError('Impossible d’enregistrer tous les réglages.');
            }
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['save_invoicepresentation_exemption'])) {
            $provided = $_POST['invoicepresentation_token'] ?? null;
            if (!is_string($provided) || !hash_equals($token, $provided)) {
                $feedback = $this->displayError('La session a expiré. Rechargez la page.');
            } else {
                try {
                    $this->saveExemption();
                    $feedback = $this->displayConfirmation('Motif enregistré pour cette facture.');
                } catch (RuntimeException $error) {
                    $exemptionValues = array_filter($_POST, 'is_string');
                    $feedback = $this->displayError(Tools::safeOutput($error->getMessage()));
                }
            }
        }

        $url = $this->context->link->getAdminLink('AdminModules', true, [], ['configure' => $this->name]);

        return $feedback . '<form class="panel" method="post" action="' . Tools::safeOutput($url) . '">
            <h3>Présentation des factures PDF</h3>
            <input type="hidden" name="invoicepresentation_token" value="' . $token . '">'
            . $this->renderChoice(self::TTC, 'Afficher les lignes et sous-totaux en TTC', 'Choisis Non pour la présentation standard de PrestaShop. Le récapitulatif conserve le total HT, la TVA et le total TTC selon le régime de la facture.')
            . $this->renderChoice(self::VAT, 'Afficher le numéro de TVA du client', 'Affiche le numéro de TVA s’il est renseigné dans l’adresse de facturation de la commande.')
            . $this->renderChoice(self::IDENTIFIERS, 'Afficher le SIRET/NIF du client', 'Affiche le SIRET du compte client ou, selon les données disponibles, le SIRET/NIF de son adresse de facturation professionnelle.')
            . '<button class="btn btn-primary" type="submit" name="save_invoicepresentation" value="1">Enregistrer</button>
        </form>' . $this->renderExemptionForm($url, $token, $exemptionValues);
    }

    private function renderChoice(string $key, string $label, string $help): string
    {
        $enabled = (bool) Configuration::get($key);

        return '<div class="form-group">
            <label for="' . $key . '">' . Tools::safeOutput($label) . '</label>
            <select class="form-control fixed-width-lg" id="' . $key . '" name="' . $key . '">
                <option value="0"' . ($enabled ? '' : ' selected') . '>Non</option>
                <option value="1"' . ($enabled ? ' selected' : '') . '>Oui</option>
            </select>
            <p class="help-block">' . Tools::safeOutput($help) . '</p>
        </div>';
    }
}
