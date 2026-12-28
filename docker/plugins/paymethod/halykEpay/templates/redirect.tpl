{**
 * Opens the bank's payment page with the bank's own script, as its documentation asks.
 *}
{include file="frontend/components/header.tpl" pageTitle="plugins.paymethod.halykEpay.pageTitle"}

<div class="page page_payment_form jps_payment">
	<h1 class="page_title">{translate key="plugins.paymethod.halykEpay.pageTitle"}</h1>
	<p>{translate key="plugins.paymethod.halykEpay.redirecting"}</p>
	<p id="jpsPaymentFailed" hidden>
		{translate key="plugins.paymethod.halykEpay.scriptFailed"}
		<a href="{$payUrl|escape}">{translate key="plugins.paymethod.halykEpay.tryAgain"}</a>
	</p>
</div>

<script>var jpsPayment = {$payment};</script>
{literal}
<script>
	function jpsOpenBankPage() {
		if (window.halyk && typeof window.halyk.pay === 'function') {
			window.halyk.pay(jpsPayment);
		} else {
			document.getElementById('jpsPaymentFailed').hidden = false;
		}
	}
</script>
{/literal}
<script src="{$bankScript|escape}" onload="jpsOpenBankPage()" onerror="jpsOpenBankPage()"></script>

{include file="frontend/components/footer.tpl"}
