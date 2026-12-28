<?php

/**
 * The journal's theme. It builds on OJS's default theme, so OJS updates keep working, and changes only
 * what the journal needs: its own home page and footer, and styles in the journal's colour.
 *
 * The colour and fonts are the default theme's options (Website > Appearance > Theme in OJS, or
 * "theme" in journal/settings.json). Everything the theme shows comes from the journal's settings.
 */

namespace APP\plugins\themes\jpsTheme;

use APP\core\Application;
use PKP\context\Context;
use PKP\plugins\Hook;
use PKP\plugins\ThemePlugin;
use PKP\submission\reviewAssignment\ReviewAssignment;

class JpsThemePlugin extends ThemePlugin
{
    private const DEFAULT_COLOUR = '#1E6292';

    public function init()
    {
        $this->setParent('defaultthemeplugin');

        // Our home page always shows the journal's description, so this switch would do nothing.
        $this->removeOption('showDescriptionInJournalIndex');

        // Compiled together with the default theme's styles, so they can use its variables and ours
        // override its rules.
        $this->modifyStyle('stylesheet', [
            'addLess' => ['styles/jps.less'],
            'addLessVariables' => '@primary: ' . self::readableOnWhite($this->baseColour()) . ';',
        ]);

        Hook::add('TemplateManager::display', $this->assignTemplateData(...));
    }

    public function getDisplayName()
    {
        return __('plugins.themes.jpsTheme.name');
    }

    public function getDescription()
    {
        return __('plugins.themes.jpsTheme.description');
    }

    public function getContextSpecificPluginSettingsFile()
    {
        return $this->getPluginPath() . '/settings.xml';
    }

    public function getInstallSitePluginSettingsFile()
    {
        return $this->getPluginPath() . '/settings.xml';
    }

    /** Gives the templates what they show about the journal, as `$jps`. */
    public function assignTemplateData(string $hookName, array $args): bool
    {
        [$templateMgr] = $args;
        $context = Application::get()->getRequest()->getContext();
        if ($context instanceof Context) {
            $templateMgr->assign('jps', $this->journalFacts($context));
        }
        return Hook::CONTINUE;
    }

    /** @return array<string, mixed> */
    private function journalFacts(Context $context): array
    {
        $license = self::license((string) $context->getData('licenseUrl'));

        $facts = [];
        $reviewMode = (int) $context->getData('defaultReviewMode');
        if (in_array($reviewMode, [
            ReviewAssignment::SUBMISSION_REVIEW_METHOD_ANONYMOUS,
            ReviewAssignment::SUBMISSION_REVIEW_METHOD_DOUBLEANONYMOUS,
            ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN,
        ], true)) {
            $reviewers = (int) $context->getData('numReviewsPerSubmission');
            $facts[] = [
                'title' => __("plugins.themes.jpsTheme.fact.review.{$reviewMode}"),
                'text' => $reviewers > 1
                    ? __('plugins.themes.jpsTheme.fact.review.reviewers', ['reviewers' => $reviewers])
                    : __('plugins.themes.jpsTheme.fact.review.text'),
            ];
        }
        if ($license) {
            $facts[] = [
                'title' => __('plugins.themes.jpsTheme.fact.openAccess'),
                'text' => __('plugins.themes.jpsTheme.fact.openAccess.text', ['license' => $license['name']]),
            ];
        }
        $fee = (float) $context->getData('publicationFee');
        if ($context->getData('paymentsEnabled') && $fee > 0) {
            $facts[] = [
                'title' => __('plugins.themes.jpsTheme.fact.fee'),
                'text' => __('plugins.themes.jpsTheme.fact.fee.text', [
                    'amount' => rtrim(rtrim(number_format($fee, 2, '.', ''), '0'), '.'),
                    'currency' => (string) $context->getData('currency'),
                ]),
            ];
        }

        return [
            'facts' => $facts,
            'license' => $license,
            'onlineIssn' => $context->getData('onlineIssn'),
            'printIssn' => $context->getData('printIssn'),
            'publisher' => $context->getData('publisherInstitution'),
            'publisherUrl' => $context->getData('publisherUrl'),
            'contactName' => $context->getData('contactName'),
            'contactEmail' => $context->getData('contactEmail'),
            'mailingAddress' => $context->getData('mailingAddress'),
            'year' => date('Y'),
        ];
    }

    /**
     * The licence's short name, e.g. "CC BY 4.0" for a Creative Commons licence.
     *
     * @return ?array{url: string, name: string}
     */
    private static function license(string $url): ?array
    {
        if ($url === '') {
            return null;
        }
        $name = preg_match('#creativecommons\.org/licenses/([a-z-]+)/(\d\.\d)#i', $url, $m)
            ? 'CC ' . strtoupper($m[1]) . ' ' . $m[2]
            : __('plugins.themes.jpsTheme.license.other');
        return ['url' => $url, 'name' => $name];
    }

    /** The colour option as #rrggbb. */
    private function baseColour(): string
    {
        $colour = (string) $this->getOption('baseColour');
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i', $colour, $m)) {
            $colour = "#{$m[1]}{$m[1]}{$m[2]}{$m[2]}{$m[3]}{$m[3]}";
        }
        return preg_match('/^#[0-9a-f]{6}$/i', $colour) ? strtolower($colour) : self::DEFAULT_COLOUR;
    }

    /**
     * The colour, darkened until text in it on white has the contrast WCAG asks for (4.5:1), for links
     * and buttons. A dark colour is used as it is.
     */
    public static function readableOnWhite(string $colour): string
    {
        $rgb = sscanf($colour, '#%02x%02x%02x');
        while (self::contrastWithWhite($rgb) < 4.5) {
            $rgb = array_map(fn (int $channel) => (int) floor($channel * 0.92), $rgb);
        }
        return vsprintf('#%02x%02x%02x', $rgb);
    }

    /** @param int[] $rgb */
    private static function contrastWithWhite(array $rgb): float
    {
        [$r, $g, $b] = array_map(function (int $channel) {
            $c = $channel / 255;
            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $rgb);
        return 1.05 / (0.2126 * $r + 0.7152 * $g + 0.0722 * $b + 0.05);
    }
}
