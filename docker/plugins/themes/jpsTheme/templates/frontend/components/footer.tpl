{**
 * The site's footer. Replaces OJS's lib/pkp/templates/frontend/components/footer.tpl: the same sidebar,
 * scripts and hooks, with the journal's details in place of the OJS logo. The footer text editors set in
 * OJS (Website > Appearance > Footer) is shown too.
 *
 * @uses $jps array What the theme shows about the journal, from JpsThemePlugin::journalFacts()
 * @uses $isFullWidth bool Whether the page is shown without sidebars
 *
 * @hook Templates::Common::Sidebar []
 * @hook Templates::Common::Footer::PageFooter []
 *}

	</div><!-- pkp_structure_main -->

	{* Sidebars *}
	{if empty($isFullWidth)}
		{capture assign="sidebarCode"}{call_hook name="Templates::Common::Sidebar"}{/capture}
		{if $sidebarCode}
			<div class="pkp_structure_sidebar left" role="complementary">
				{$sidebarCode}
			</div><!-- pkp_sidebar.left -->
		{/if}
	{/if}
</div><!-- pkp_structure_content -->

<div class="pkp_structure_footer_wrapper" role="contentinfo">
	<a id="pkp_content_footer"></a>

	<div class="pkp_structure_footer jps_footer">

		{if $currentContext && $jps}
			<div class="jps_footer_columns">
				<section class="jps_footer_column">
					<h2>{$currentContext->getLocalizedName()|escape}</h2>
					{if $jps.onlineIssn}
						<p>{translate key="plugins.themes.jpsTheme.footer.onlineIssn" issn=$jps.onlineIssn|escape}</p>
					{/if}
					{if $jps.printIssn}
						<p>{translate key="plugins.themes.jpsTheme.footer.printIssn" issn=$jps.printIssn|escape}</p>
					{/if}
					{if $jps.publisher}
						<p>
							{translate key="plugins.themes.jpsTheme.footer.publishedBy"}
							{if $jps.publisherUrl}
								<a href="{$jps.publisherUrl|escape}">{$jps.publisher|escape}</a>
							{else}
								{$jps.publisher|escape}
							{/if}
						</p>
					{/if}
				</section>

				<section class="jps_footer_column">
					<h2>{translate key="plugins.themes.jpsTheme.footer.contact"}</h2>
					{if $jps.contactName}
						<p>{$jps.contactName|escape}</p>
					{/if}
					{if $jps.contactEmail}
						<p><a href="mailto:{$jps.contactEmail|escape}">{$jps.contactEmail|escape}</a></p>
					{/if}
					{if $jps.mailingAddress}
						<p>{$jps.mailingAddress|escape|nl2br}</p>
					{/if}
				</section>

				<nav class="jps_footer_column" aria-labelledby="jpsFooterLinks">
					<h2 id="jpsFooterLinks">{translate key="plugins.themes.jpsTheme.footer.links"}</h2>
					<ul>
						<li><a href="{url page="about"}">{translate key="about.aboutContext"}</a></li>
						<li><a href="{url page="about" op="submissions"}">{translate key="about.submissions"}</a></li>
						<li><a href="{url page="about" op="editorialMasthead"}">{translate key="common.editorialMasthead"}</a></li>
						<li><a href="{url page="about" op="privacy"}">{translate key="manager.setup.privacyStatement"}</a></li>
						<li><a href="{url page="about" op="contact"}">{translate key="about.contact"}</a></li>
					</ul>
				</nav>
			</div>
		{/if}

		{if $pageFooter}
			<div class="pkp_footer_content">
				{$pageFooter}
			</div>
		{/if}

		<div class="jps_footer_bottom">
			{if $jps && $jps.license}
				<p>
					{translate key="plugins.themes.jpsTheme.footer.license"}
					<a rel="license" href="{$jps.license.url|escape}">{$jps.license.name|escape}</a>.
				</p>
			{/if}
			<p>
				<a href="{url page="about" op="aboutThisPublishingSystem"}">{translate key="plugins.themes.jpsTheme.footer.platform"}</a>
			</p>
		</div>
	</div>
</div><!-- pkp_structure_footer_wrapper -->

</div><!-- pkp_structure_page -->

{load_script context="frontend"}

{call_hook name="Templates::Common::Footer::PageFooter"}
</body>
</html>
