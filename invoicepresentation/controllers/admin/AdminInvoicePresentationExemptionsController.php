<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class AdminInvoicePresentationExemptionsController extends ModuleAdminController
{
    public function initContent()
    {
        parent::initContent();

        $url = $this->context->link->getAdminLink(
            'AdminModules',
            true,
            [],
            ['configure' => 'invoicepresentation']
        );
        Tools::redirectAdmin($url . '#invoicepresentation-exemptions');
    }
}
