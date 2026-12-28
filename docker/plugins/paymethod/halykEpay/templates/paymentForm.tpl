{**
 * The page behind the payment link: what is being paid for, and a button that starts the card payment.
 *}
{include file="frontend/components/header.tpl" pageTitle="plugins.paymethod.halykEpay.pageTitle"}

<div class="page page_payment_form jps_payment">
	<h1 class="page_title">{translate key="plugins.paymethod.halykEpay.pageTitle"}</h1>

	<table class="cmp_table">
		<tr>
			<th scope="row">{translate key="plugins.paymethod.halykEpay.item"}</th>
			<td>{$itemName|escape}{if $title}: {$title|escape}{/if}</td>
		</tr>
		<tr>
			<th scope="row">{translate key="plugins.paymethod.halykEpay.amount"}</th>
			<td>{$amount|escape} {$currency|escape}</td>
		</tr>
	</table>

	{if $sandbox}
		<p>{translate key="common.sandbox"}</p>
	{else}
		<p>{translate key="plugins.paymethod.halykEpay.howItWorks"}</p>
		<form method="post" action="{url page="payment" op="plugin" path=$pluginName|to_array:"start"}">
			{csrf}
			<input type="hidden" name="queuedPaymentId" value="{$queuedPaymentId|escape}">
			<button type="submit" class="cmp_button jps_button_primary">
				{translate key="plugins.paymethod.halykEpay.payButton" amount=$amount|escape currency=$currency|escape}
			</button>
		</form>
	{/if}
</div>

{include file="frontend/components/footer.tpl"}
