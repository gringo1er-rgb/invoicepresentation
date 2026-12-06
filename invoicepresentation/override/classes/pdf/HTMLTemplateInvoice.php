<?php

class HTMLTemplateInvoice extends HTMLTemplateInvoiceCore
{
    protected function getTemplate($template_name)
    {
        if (!in_array($template_name, ['invoice.product-tab', 'invoice.total-tab', 'invoice.addresses-tab', 'invoice.summary-tab'], true)
            || !Module::isEnabled('invoicepresentation')
            || !Module::getInstanceByName('invoicepresentation')
        ) {
            return parent::getTemplate($template_name);
        }

        $shopId = (int) $this->order->id_shop;
        if ($template_name === 'invoice.addresses-tab') {
            $addresses = $this->smarty->getTemplateVars('addresses');
            if (!isset($addresses['invoice']) || !$addresses['invoice'] instanceof Address) {
                return parent::getTemplate($template_name);
            }

            $address = $addresses['invoice'];
            $customer = new Customer((int) $this->order->id_customer);
            $vat = trim((string) $address->vat_number);
            $siret = trim((string) $customer->siret);
            $taxId = trim((string) $address->dni);
            $professional = trim((string) $address->company) !== '' || $vat !== '' || $siret !== '';
            $showVat = (bool) Configuration::get(InvoicePresentation::VAT, null, null, $shopId);
            $showTaxId = $professional && Configuration::get(InvoicePresentation::IDENTIFIERS, null, null, $shopId);

            $this->smarty->assign([
                'invoice_address' => $this->formatInvoicePresentationAddress($address, 'PS_INVCE_INVOICE_ADDR_RULES', $shopId),
                'invoicepresentation_vat' => $showVat ? $vat : '',
                'invoicepresentation_tax_id' => $showTaxId ? ($siret !== '' ? $siret : $taxId) : '',
            ]);

            if (isset($addresses['delivery']) && $addresses['delivery'] instanceof Address) {
                $this->smarty->assign(
                    'delivery_address',
                    $this->formatInvoicePresentationAddress($addresses['delivery'], 'PS_INVCE_DELIVERY_ADDR_RULES', $shopId)
                );
            }
        } elseif ($template_name !== 'invoice.summary-tab' && !Configuration::get(InvoicePresentation::TTC, null, null, $shopId)) {
            return rtrim(_PS_PDF_DIR_, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $template_name . '.tpl';
        }

        return _PS_MODULE_DIR_ . 'invoicepresentation/views/templates/pdf/' . $template_name . '.tpl';
    }

    private function formatInvoicePresentationAddress(Address $address, string $ruleName, int $shopId): string
    {
        $rules = json_decode((string) Configuration::get($ruleName, null, null, $shopId), true) ?: [];
        $rules['avoid'] = array_merge($rules['avoid'] ?? [], ['vat_number', 'dni', 'Customer:siret']);

        return AddressFormat::generateAddress($address, $rules, '<br />', ' ');
    }
}
