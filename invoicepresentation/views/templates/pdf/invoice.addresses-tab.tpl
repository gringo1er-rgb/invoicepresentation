{**
 * For the full copyright and license information, please view the
 * docs/licenses/LICENSE.txt file that was distributed with this source code.
 *}
<table id="addresses-tab" cellspacing="0" cellpadding="0">
	<tr>
		<td width="50%">{if $delivery_address}<span class="bold">{l s='Delivery address' d='Shop.Pdf' pdf='true'}</span><br/><br/>
				{$delivery_address}
			{/if}
		</td>
		<td width="50%"><span class="bold">{l s='Billing address' d='Shop.Pdf' pdf='true'}</span><br/><br/>
				{$invoice_address}
                {if !empty($invoicepresentation_exempt_customer_vat)}
                    <br />{l s='VAT number' d='Shop.Forms.Labels'} {$invoicepresentation_exempt_customer_vat|escape:'html':'UTF-8'}
                {elseif $invoicepresentation_vat ne ''}
                    <br />{l s='VAT number' d='Shop.Forms.Labels'} {$invoicepresentation_vat|escape:'html':'UTF-8'}
                {/if}
                {if $invoicepresentation_tax_id ne ''}
                    <br />{l s='SIRET/NIF' d='Modules.Invoicepresentation.Shop'} {$invoicepresentation_tax_id|escape:'html':'UTF-8'}
                {/if}
		</td>
	</tr>
</table>

{if !empty($invoicepresentation_exemption)}
    <p>{$invoicepresentation_exemption|escape:'html':'UTF-8'}
    {if !empty($invoicepresentation_exempt_seller_vat)}
        <br />{l s='Seller VAT number' d='Modules.Invoicepresentation.Shop'} {$invoicepresentation_exempt_seller_vat|escape:'html':'UTF-8'}
    {/if}</p>
{/if}
