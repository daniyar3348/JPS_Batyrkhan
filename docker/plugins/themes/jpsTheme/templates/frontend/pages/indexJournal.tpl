{**
 * The journal's home page. Replaces OJS's templates/frontend/pages/indexJournal.tpl and keeps what it
 * shows (highlights, homepage image, announcements, current issue, additional content) and its hook.
 * Adds, before them, what the journal is, how to submit and the facts authors look for first.
 *
 * @uses $jps array What the theme shows about the journal, from JpsThemePlugin::journalFacts()
 *
 * @hook Templates::Index::journal []
 *}
{include file="frontend/components/header.tpl" pageTitleTranslated=$currentJournal->getLocalizedName()}

<div class="page_index_journal jps_home">

	{call_hook name="Templates::Index::journal"}

	{if $highlights->count()}
		{include file="frontend/components/highlights.tpl" highlights=$highlights}
	{/if}

	<section class="jps_intro" aria-labelledby="jpsIntroHeading">
		<h2 id="jpsIntroHeading" class="jps_eyebrow">{translate key="plugins.themes.jpsTheme.home.about"}</h2>
		{if $currentContext->getLocalizedData('description')}
			<div class="jps_intro_text">
				{$currentContext->getLocalizedData('description')}
			</div>
		{/if}
		<div class="jps_actions">
			<a class="jps_button jps_button_primary" href="{url page="submission"}">
				{translate key="plugins.themes.jpsTheme.home.submit"}
			</a>
			<a class="jps_button" href="{url page="about" op="submissions"}">
				{translate key="plugins.themes.jpsTheme.home.guidelines"}
			</a>
		</div>
	</section>

	{if $jps.facts}
		<section class="jps_facts_section" aria-labelledby="jpsFactsHeading">
			<h2 id="jpsFactsHeading" class="pkp_screen_reader">{translate key="plugins.themes.jpsTheme.home.facts"}</h2>
			<ul class="jps_facts">
				{foreach from=$jps.facts item=fact}
					<li class="jps_fact">
						<h3 class="jps_fact_title">{$fact.title|escape}</h3>
						<p class="jps_fact_text">{$fact.text|escape}</p>
					</li>
				{/foreach}
			</ul>
			<a class="read_more" href="{url page="about"}">{translate key="plugins.themes.jpsTheme.home.moreAbout"}</a>
		</section>
	{/if}

	{if $activeTheme && !$activeTheme->getOption('useHomepageImageAsHeader') && $homepageImage}
		<div class="homepage_image">
			<img src="{$publicFilesDir}/{$homepageImage.uploadName|escape:"url"}"{if $homepageImage.altText} alt="{$homepageImage.altText|escape}"{/if}>
		</div>
	{/if}

	{include file="frontend/objects/announcements_list.tpl" numAnnouncements=$numAnnouncementsHomepage}

	{if $issue}
		<section class="current_issue">
			<a id="homepageIssue"></a>
			<h2>
				{translate key="journal.currentIssue"}
			</h2>
			<div class="current_issue_title">
				{$issue->getIssueIdentification()|escape}
			</div>
			{include file="frontend/objects/issue_toc.tpl" heading="h3"}
			<a href="{url router=PKP\core\PKPApplication::ROUTE_PAGE page="issue" op="archive"}" class="read_more">
				{translate key="journal.viewAllIssues"}
			</a>
		</section>
	{else}
		{* Until the first issue is out, the space for it invites submissions. *}
		<section class="jps_call" aria-labelledby="jpsCallHeading">
			<h2 id="jpsCallHeading">{translate key="plugins.themes.jpsTheme.home.call.title"}</h2>
			<p>{translate key="plugins.themes.jpsTheme.home.call.text"}</p>
			<a class="jps_button jps_button_primary" href="{url page="submission"}">
				{translate key="plugins.themes.jpsTheme.home.submit"}
			</a>
		</section>
	{/if}

	{if $additionalHomeContent}
		<div class="additional_content">
			{$additionalHomeContent}
		</div>
	{/if}
</div><!-- .page -->

{include file="frontend/components/footer.tpl"}
