<?php

namespace Serps\SearchEngine\Google\Parser\Evaluated\Rule\Natural;

use Serps\Core\Serp\BaseResult;
use Serps\Core\Serp\IndexedResultSet;
use Serps\SearchEngine\Google\Page\GoogleDom;
use Serps\SearchEngine\Google\NaturalResultType;
use SM\Backend\SerpParser\RuleLoaderService;
use SM\Backend\Log\Logger;

class SGEWidget implements \Serps\SearchEngine\Google\Parser\ParsingRuleInterface
{
    /**
     * Parser mode constants for self-healing parser integration
     */
    const MODE_HARDCODED = 0;
    const MODE_DATABASE = 1;
    const MODE_COMPARISON = 2;
    const MODE_CANDIDATE_TESTING = 3;

    /**
     * Minimum trimmed text length for a <button>/<svg> wrapper to count as content (kept)
     * rather than an interactive/decorative control (removed). The June 2026 AIO layout wraps
     * each collapsible answer section in a <button class="vDOt8c…"> and renders some answer text
     * inside <svg><text>, so blanket-removing buttons/svgs strips the expanded answer. Genuine
     * controls (Close, expand toggles, icons) carry little/no text and stay below this threshold.
     * See removeElements() / removeSvgElements().
     */
    const MIN_CONTENT_TEXT_LENGTH = 30;

    protected $hasSerpFeaturePosition = false;
    protected $hasSideSerpFeaturePosition = false;

    protected $removeStyles = true;
    protected $removeScripts = true;

    protected $jslDhCallsCount = 0;
    protected $aioIdFound = false;
    protected $loaderShell = false;
    protected $generatingPlaceholder = false;

    // Per-widget counters for /goto citation hrefs (flushed to Logger in extractWidgetData)
    protected $gotoCitationLinksRecovered = 0;
    protected $gotoCitationLinksDropped = 0;

    // 869f03u8a: google-internal hrefs dropped instead of stored as citations
    protected $googleInternalLinksDropped = 0;

    // Rule ids under test in MODE_CANDIDATE_TESTING (live + candidate − replaced), set per parse()
    protected $additionalRule = null;

    /**
     * Get the feature name based on mobile flag.
     */
    protected static function getFeatureName($isMobile)
    {
        return $isMobile ? 'sge_widget_mobile' : 'sge_widget';
    }

    /**
     * 1an339rk1b2: Google renders expanded People Also Ask answers with the AIO component (#eKIzJc / ZLxsqf),
     * so an AIO root inside a related-question-pair is a PAA answer, not the page's AI Overview.
     */
    public static function isInsidePeopleAlsoAsk(GoogleDom $dom, $node)
    {
        return $dom->getXpath()->query(
            "ancestor::*[contains(concat(' ', normalize-space(@class), ' '), ' related-question-pair ')]",
            $node
        )->length > 0;
    }

    public function match(GoogleDom $dom, \Serps\Core\Dom\DomElement $node, $useDbRules = self::MODE_HARDCODED)
    {
        if (self::isInsidePeopleAlsoAsk($dom, $node)) {
            return self::RULE_MATCH_NOMATCH;
        }

        if ($useDbRules === self::MODE_DATABASE || $useDbRules === self::MODE_CANDIDATE_TESTING) {
            // Candidate testing (mode 3) consults the heal candidate so a renamed
            // container can validate; mode 1 uses live rules as before.
            $matchRules = ($useDbRules === self::MODE_CANDIDATE_TESTING)
                ? RuleLoaderService::getCandidateMatchRulesForFeatures(['sge_widget_match', 'sge_widget_mobile_match'])
                : array_unique(array_merge(
                    RuleLoaderService::getRulesForFeature('sge_widget_match'),
                    RuleLoaderService::getRulesForFeature('sge_widget_mobile_match')
                ));

            if (!empty($matchRules)) {
                $matchXpath = implode(' | ', $matchRules);
                $matchResult = $dom->getXpath()->query($matchXpath, $node);
                if ($matchResult->length > 0) {
                    return $this->isWidget($dom, $node, $useDbRules) ? self::RULE_MATCH_MATCHED : self::RULE_MATCH_NOMATCH;
                }
                return self::RULE_MATCH_NOMATCH;
            }
            // No DB rules found — fall through to hardcoded
        }

        if ($node->getAttribute('jsname') == 'ZLxsqf' && $this->isWidget($dom, $node, $useDbRules)) {
            return self::RULE_MATCH_MATCHED;
        }

        if ($node->getAttribute('id') =='eKIzJc' && $this->isWidget($dom, $node, $useDbRules)) {
            return self::RULE_MATCH_MATCHED;
        }

        return self::RULE_MATCH_NOMATCH;
    }

    protected function getType($isMobile)
    {
        return $isMobile ? NaturalResultType::SGE_WIDGET_MOBILE : NaturalResultType::SGE_WIDGET;
    }

    public function parse(GoogleDom $dom, \DomElement $node, IndexedResultSet $resultSet, $isMobile = false, array $doNotRemoveSrsltidForDomains = [], $useDbRules = self::MODE_HARDCODED, $additionalRule = null)
    {
        $localNode = clone $node;
        $this->additionalRule = $additionalRule;

        if (!empty($resultSet->getResultsByType($this->getType($isMobile))->getItems())) { return; }
        $resultSet->addItem(new BaseResult($this->getType($isMobile), $this->extractWidgetData($dom, $localNode, $useDbRules, $isMobile), $localNode, $this->hasSerpFeaturePosition, $this->hasSideSerpFeaturePosition));
    }

    protected function isWidget(GoogleDom $dom, $node, $useDbRules = self::MODE_HARDCODED)
    {
        // Button detection is hardcoded — see SGEButton.php docblock for the rationale.
        $generateButton = $dom->xpathQuery('descendant::div[@jsname="B76aWe"]', $node);
        return $generateButton->length == 0;
    }

    protected function isWidgetLoaded(GoogleDom $dom, $node, $useDbRules = self::MODE_HARDCODED, $isMobile = false)
    {
        $this->loaderShell = false;
        $this->generatingPlaceholder = false;

        // 1an339rhqf1: Google's "Generating" placeholder, captured before the answer rendered, can sit next to an
        // aimc container that holds no answer, which the checks below would accept. A visible "Generating"
        // progress bar inside the AIO root means the answer has not loaded (0 of 46 rendered AIOs carry one).
        $generating = $dom->xpathQuery('descendant::*[@role="progressbar" and @aria-label="Generating"]', $node);
        foreach ($generating as $bar) {
            if ($this->isElementVisible($bar)) {
                $this->generatingPlaceholder = true;
                return false;
            }
        }

        // Widget loaded checks remain hardcoded — they have complex positional semantics
        // (progressbar visibility → return false, folsrch presence → return true, bsmXxe fallback → return true)
        // that don't fit the "interchangeable rules" DB model. The rules are stored in DB for
        // tracking/investigation but the actual logic stays here.

        // Check if there's a visible progressbar inside a folsrch container (AIO content area)
        // The AIO progressbar lives in a folsrch-* sibling element, not inside the widget node itself
        $progressBar = $dom->xpathQuery('//div[starts-with(@id, "folsrch-")]//div[@role="progressbar"]', $node);
        if ($progressBar->length > 0) {
            // Check if any AIO progressbar is actually visible (not hidden by CSS)
            foreach ($progressBar as $bar) {
                if ($this->isElementVisible($bar)) {
                    return false;
                }
            }
        }

        // folsrch-* elements are siblings of the widget node, not descendants — search from document root
        $widgetContent = $dom->xpathQuery('//div[starts-with(@id, "folsrch-")]', $node);

        if ($widgetContent->length > 0) {
            // 869fgpan3: a folsrch-response-* loader shell whose answer never rendered (no aimc
            // subtree, no enriched bsmXxe) is not loaded; otherwise it is stored as the day's AIO.
            // The widget node is checked too: jsl.dh enrichment fills a detached clone, not the page.
            $responseShell = $dom->xpathQuery('//div[starts-with(@id, "folsrch-response-")]', $node);
            $answer = $dom->xpathQuery('//*[@data-subtree="aimc"] | //*[contains(@class, "bsmXxe") and ./*]'
                . ' | descendant::*[@data-subtree="aimc"] | descendant::*[contains(@class, "bsmXxe") and ./*]', $node);
            if ($responseShell->length > 0 && $answer->length == 0) {
                $this->loaderShell = true;
                return false;
            }
            return true;
        }

        // New AIO variant: AIO content is server-rendered inside a data-subtree="aimc" container
        // (no folsrch-* deferred loading, no bsmXxe placeholders to enrich)
        $aimcSubtree = $dom->xpathQuery('descendant::*[@data-subtree="aimc"]', $node);
        if ($aimcSubtree->length > 0) {
            return true;
        }

        // Fallback: if folsrch- is not found but bsmXxe elements were enriched with children, consider loaded
        $enrichedElements = $dom->xpathQuery('descendant::*[contains(@class, "bsmXxe") and ./*]', $node);
        if ($enrichedElements->length > 0) {
            return true;
        }

        return false;
    }

    protected function isElementVisible($element)
    {
        $current = $element;

        while ($current && $current instanceof \DOMElement) {
            // Check if element has style attribute with display:none or visibility:hidden
            if ($current->hasAttribute('style')) {
                $style = $current->getAttribute('style');

                // Check for display:none
                if (preg_match('/display\s*:\s*none/i', $style)) {
                    return false;
                }

                // Check for visibility:hidden
                if (preg_match('/visibility\s*:\s*hidden/i', $style)) {
                    return false;
                }
            }

            // Check if element has a class that might indicate it's hidden
            if ($current->hasAttribute('class')) {
                $classes = $current->getAttribute('class');

                // Common hidden classes in Google's UI
                $hiddenClasses = ['hidden', 'invisible', 'hide'];
                foreach ($hiddenClasses as $hiddenClass) {
                    if (strpos($classes, $hiddenClass) !== false) {
                        return false;
                    }
                }
            }

            // Traverse to the parent node
            $current = $current->parentNode;
        }

        // If no obvious hiding styles/classes found in the element or its ancestors, consider it visible
        return true;
    }

    protected function extractWidgetData($dom, $node, $useDbRules = self::MODE_HARDCODED, $isMobile = false)
    {
        // Keep a clone of the real DOM; We're transforming the node, so we need to keep the original for later use
        $originalDom = clone $dom->getDom();

        $urls = [];
        $data = [
            NaturalResultType::SGE_WIDGET_LOADED  => false,
            NaturalResultType::SGE_WIDGET_LINKS   => [],
            NaturalResultType::SGE_WIDGET_BASE    => '',
            NaturalResultType::SGE_WIDGET_DIAGNOSTICS => [
                'jsl_dh_calls_count' => 0,
                'widget_not_loaded_reason' => null,
                'link_selectors_matched' => [],
                'content_length' => 0,
                'aio_id_found' => false,
                'goto_citation_links_recovered' => 0,
                'goto_citation_links_dropped' => 0,
                'google_internal_links_dropped' => 0,
                'source_card_fallback_links' => 0,
                'chip_payload_fallback_links' => 0,
                'aimc_source_chip_fallback_links' => 0,
                'aimc_chip_card_fallback_links' => 0,
                'aimc_goto_chip_fallback_links' => 0,
            ],
        ];

        $this->googleInternalLinksDropped = 0;
        $this->redirectTokenUrls = [];
        $this->jslDhCallsCount = 0;
        $this->aioIdFound = false;
        $this->gotoCitationLinksRecovered = 0;
        $this->gotoCitationLinksDropped = 0;

        // Citation headlines live on the sources-panel cards, a different surface
        // than the anchors walked below; index them from the untouched page.
        $pageHtml = $originalDom->saveHTML();
        $this->headlineIndex = $this->indexHeadlines($pageHtml);
        $this->redirectTokenUrls = $this->indexRedirectTokenPayloads($pageHtml);

        // First, enrich the content with all dynamic data
        $this->enrichContentWithDynamicData($dom, $node, $originalDom);

        // Check again if widget is loaded after enrichment (progressbar might be visible after enrichment)
        $data[NaturalResultType::SGE_WIDGET_LOADED] = $this->isWidgetLoaded($dom, $node, $useDbRules, $isMobile);

        // If widget is not loaded (progressbar visible), don't extract content
        if (!$data[NaturalResultType::SGE_WIDGET_LOADED]) {
            $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['widget_not_loaded_reason'] = $this->generatingPlaceholder
                ? 'generating_placeholder'
                : ($this->loaderShell ? 'folsrch_response_without_answer' : 'progressbar_visible_or_no_folsrch');
            $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['jsl_dh_calls_count'] = $this->jslDhCallsCount;
            return $data;
        }

        // Remove display:none styles from all elements in the node
//        $this->removeDisplayNoneFromAllElements($dom, $node);

        // Hide specific element with ID folsrch-sqf-1 if it exists
        $this->hideElementById($dom, $node, 'folsrch-sqf-1');

        // Process AIO links from window.jsl.dh() calls
        $this->enrichAioLinksFromDynamicData($dom, $node, $originalDom, $urls, $data, $useDbRules, $isMobile);

        // Remove all button and svg elements
        $this->removeElements($dom, $node);

        $this->removeSvgElements($dom, $node);

        // Add display:block to OS7YA elements after everything is extracted
        $this->addDisplayBlockToOS7YA($dom, $node);

        // Remove specific classes from all elements
        $this->removeSpecificClasses($dom, $node);

        // Convert inline math (≥30, ~271 …) to plain text. Google emits the symbol only as
        // <svg><text> glyphs + an opacity:0.001 MathML mirror (both removed by cleanup), so the
        // value would vanish; the clean form is in <img data-xpm-latex>. Do it before the split so
        // both stored variants keep the symbol as text.
        $this->extractInlineMath($dom, $node);

        // Neutralize Google's AIO entrance-animation initial state (class-driven visibility:hidden /
        // transform / opacity:0) so the answer renders revealed. Done before the BASE/CONTENT split
        // so BOTH variants are correct — BASE keeps the <style> block, so removing the style alone
        // would not un-hide it there.
        $this->neutralizeAnimationInitialState($dom, $node);

        // The widget's own jsl.dh() scripts are payloads already injected above (read from
        // $originalDom). Kept whole since GoogleDom::escapeJslScriptBodies(), they would ride
        // along in BASE as up to ~250KB of script text that nothing executes.
        foreach (iterator_to_array($dom->xpathQuery('descendant::script[contains(., "jsl.dh(")]', $node)) as $jslScript) {
            $jslScript->parentNode->removeChild($jslScript);
        }

        // Now save the base content with all enrichments but before style/script removal
        $baseNode = $this->transformNode($dom, clone($node), false, false, $useDbRules, $isMobile);
        $data[NaturalResultType::SGE_WIDGET_BASE] = $baseNode->ownerDocument->saveHTML($baseNode);

        // Now remove styles and scripts for the processed content
        $node = $this->transformNode($dom, $node, $this->removeStyles, $this->removeScripts, $useDbRules, $isMobile);

        // The stripped variant is no longer shipped next to BASE (it doubled every AIO message):
        // readers derive it from SGE_WIDGET_BASE via SM\Backend\sge\SgeWidgetHtml. Its length is
        // still recorded for the diagnostics.
        $contentLength = strlen($node->ownerDocument->saveHTML($node));

        // Collect link elements AFTER AIO enrichment and node removal
        $this->extractLinkElements($dom, $node, $urls, $data, $useDbRules, $isMobile);

        // Sep 2026 mobile source cards (div[data-crb-el=kXllB] > a.POYEld, /goto href) match no link
        // rule. Fallback on an empty rule pass ONLY: as a normal rule it appends to and reorders healthy lists.
        if (empty($data[NaturalResultType::SGE_WIDGET_LINKS])) {
            $sourceCards = $dom->xpathQuery('descendant::div[@data-crb-el="kXllB"]', $node);
            if ($sourceCards->length > 0) {
                $this->processLinkElements($dom, $sourceCards, $urls, $data, true);
                $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['source_card_fallback_links'] = count($data[NaturalResultType::SGE_WIDGET_LINKS]);
            }
        }

        // No sources carousel at all: the inline chips (a.H23r4e, /url?url=CAES… blob) name their
        // destination in the TgQPHd payload that follows them. Same empty-only rule as above.
        if (empty($data[NaturalResultType::SGE_WIDGET_LINKS]) && !empty($this->redirectTokenUrls)) {
            $chips = [];
            foreach ($dom->xpathQuery('descendant::a[starts-with(@href, "/url?") or starts-with(@href, "/goto?")]', $node) as $anchor) {
                if ($this->redirectTokenUrl($anchor->getAttribute('href')) !== null) {
                    $chips[] = $anchor;
                }
            }
            $this->processLinkElements($dom, $chips, $urls, $data, true);
            $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['chip_payload_fallback_links'] = count($data[NaturalResultType::SGE_WIDGET_LINKS]);
        }

        // AI Mode-rendered AIO with no sources panel: the link chips are <button>s whose only URL is the
        // TgQPHd source tuple next to them (869fm6mgw). Same empty-only rule as above.
        if (empty($data[NaturalResultType::SGE_WIDGET_LINKS])) {
            $this->processAimcSourceChips($originalDom, $urls, $data);
            $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['aimc_source_chip_fallback_links'] = count($data[NaturalResultType::SGE_WIDGET_LINKS]);
        }

        // Link chip with an empty tuple: its sources are hidden result cards keyed by the chip's uuid
        // (869fnuxtb). Same empty-only rule as above.
        if (empty($data[NaturalResultType::SGE_WIDGET_LINKS])) {
            $this->processAimcChipCards($originalDom, $urls, $data);
            $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['aimc_chip_card_fallback_links'] = count($data[NaturalResultType::SGE_WIDGET_LINKS]);
        }

        // Dec 2026 (869ffxgvc): the chips' links are encrypted /goto, so the readers above find nothing.
        // Mostly domain-only citations, so it runs last: any reader that finds a real URL wins.
        if (empty($data[NaturalResultType::SGE_WIDGET_LINKS])) {
            $this->processAimcGotoChips($originalDom, $pageHtml, $urls, $data);
            $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['aimc_goto_chip_fallback_links'] = count($data[NaturalResultType::SGE_WIDGET_LINKS]);
        }

//        if (!empty($urls)) {
//            $this->processScriptElements($originalDom, $urls, $data);
//        }

        if (!empty($urls)) {
            $this->processMagiFeature($originalDom, $urls, $data);
        }

        // Populate final diagnostics
        $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['jsl_dh_calls_count'] = $this->jslDhCallsCount;
        $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['aio_id_found'] = $this->aioIdFound;
        $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['content_length'] = $contentLength;

        // Published, not just logged: SHP scores the citation features on whether the RULES found
        // citation anchors, and a dropped /goto anchor was still found. Without this the baseline
        // cannot tell "no citations on the SERP" from "citations found and then discarded here",
        // and the second case reads as a rule failure the AI screenshot can never agree with.
        $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['goto_citation_links_recovered'] = $this->gotoCitationLinksRecovered;
        $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['goto_citation_links_dropped'] = $this->gotoCitationLinksDropped;

        // Same reason as the /goto counters above (869f0rerj): this guard also FINDS a citation
        // anchor and then discards it, so leaving it logged-only gives SHP the identical blind
        // spot for google-internal hrefs.
        $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['google_internal_links_dropped'] = $this->googleInternalLinksDropped;

        if ($this->gotoCitationLinksRecovered > 0 || $this->gotoCitationLinksDropped > 0) {
            Logger::notice('AIO goto citation link detected - using visible domain link', [
                'device' => $isMobile ? 'mobile' : 'desktop',
                'recovered' => $this->gotoCitationLinksRecovered,
                'dropped' => $this->gotoCitationLinksDropped,
            ]);
        }

        if ($this->googleInternalLinksDropped > 0) {
            Logger::notice('AIO google-internal citation link dropped', [
                'device' => $isMobile ? 'mobile' : 'desktop',
                'dropped' => $this->googleInternalLinksDropped,
            ]);
        }

        return $data;
    }

    /**
     * Extract link elements using either DB rules or hardcoded selectors.
     * Each rule is run individually (not union) because order matters for deduplication.
     */
    /**
     * Hardcoded link selectors with their diagnostic labels.
     * Order matters — each rule is run individually for deduplication.
     */
    protected static function getHardcodedLinkSelectors()
    {
        return [
            'SGEAttributionFeedback' => 'descendant::div[@data-attrid="SGEAttributionFeedback"]',
            'BOThhc_LLtSOc' => 'descendant::*[@class="BOThhc"]//descendant::*[@class="LLtSOc"]',
            'g4PEk_LLtSOc' => 'descendant::*[@jscontroller="g4PEk"]//descendant::*[@class="LLtSOc"]',
            'uVhVib' => 'descendant::*[@class="uVhVib"]',
            'FqfzXd' => 'descendant::*[@class="FqfzXd"]',
            'NDNGvf' => 'descendant::*[@class="NDNGvf"]',
            'H23r4e' => 'descendant::*[@class="H23r4e"]',
            'muU3oe' => 'descendant::*[@class="muU3oe"]',
            'ZZh6Vb' => 'descendant::*[@class="ZZh6Vb"]',
            'target_self' => 'descendant::*[@target="_self"]',
            // Last on purpose: the class-token rules above win dedup where they still
            // match. Binds on the attrbind id, which survived the muU3oe -> PMDqCb rename.
            'attrbind_bOjMyf' => "descendant::a[contains(@data-wiz-attrbind,'bOjMyf')]",
        ];
    }

    /**
     * DB rules for one of this widget's child features. In candidate testing the heal validates the
     * rule-id set it was handed, not the live rules — reading live rules here meant no
     * _link_selectors / _aio_link_class candidate was ever applied, so every such heal failed 4/4
     * (investigation #3249). Same lookup as Hotels/Maps; falls back to live rules when no id in the
     * set belongs to $featureName.
     */
    protected function getChildFeatureRules($featureName, $useDbRules)
    {
        return ($useDbRules === self::MODE_CANDIDATE_TESTING)
            ? RuleLoaderService::getCandidateRulesForFeature($this->additionalRule, $featureName)
            : RuleLoaderService::getRulesForFeature($featureName);
    }

    /**
     * Extract link elements using either DB rules or hardcoded selectors.
     * Each rule is run individually (not union) because order matters for deduplication.
     */
    protected function extractLinkElements($dom, $node, &$urls, &$data, $useDbRules = self::MODE_HARDCODED, $isMobile = false)
    {
        $hardcodedSelectors = self::getHardcodedLinkSelectors();

        if ($useDbRules === self::MODE_DATABASE || $useDbRules === self::MODE_CANDIDATE_TESTING) {
            $featurePrefix = self::getFeatureName($isMobile);
            $linkRules = $this->getChildFeatureRules($featurePrefix . '_link_selectors', $useDbRules);

            if (!empty($linkRules)) {
                // Build a reverse map from XPath to diagnostic label for consistency
                $xpathToLabel = array_flip($hardcodedSelectors);
                $linkRulesSet = array_flip($linkRules);

                // Reorder DB rules to match hardcoded order: hardcoded-matching rules first
                // (in hardcoded order), then any DB-only rules appended at the end.
                // This ensures sge_widget_links are extracted in the same order as hardcoded mode.
                $orderedRules = [];
                foreach ($hardcodedSelectors as $label => $xpath) {
                    if (isset($linkRulesSet[$xpath])) {
                        $orderedRules[] = $xpath;
                    }
                }
                foreach ($linkRules as $rule) {
                    if (!isset($xpathToLabel[$rule])) {
                        $orderedRules[] = $rule;
                    }
                }

                $selectorMatches = [];
                foreach ($hardcodedSelectors as $label => $xpath) {
                    if (isset($linkRulesSet[$xpath])) {
                        $selectorMatches[$label] = 0;
                    }
                }

                foreach ($orderedRules as $index => $rule) {
                    $linkElements = $dom->xpathQuery($rule, $node);
                    // Use the hardcoded label if available, otherwise use indexed key
                    $label = isset($xpathToLabel[$rule]) ? $xpathToLabel[$rule] : 'db_selector_' . $index;
                    $selectorMatches[$label] = $linkElements->length;
                    if ($linkElements->length > 0) {
                        $this->processLinkElements($dom, $linkElements, $urls, $data);
                    }
                }
                $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['link_selectors_matched'] = $selectorMatches;
                return;
            }
            // No DB rules — fall through to hardcoded
        }

        // Hardcoded link selectors
        $selectorMatches = [];
        foreach ($hardcodedSelectors as $label => $xpath) {
            $linkElements = $dom->xpathQuery($xpath, $node);
            $selectorMatches[$label] = $linkElements->length;
            if ($linkElements->length > 0) {
                $this->processLinkElements($dom, $linkElements, $urls, $data);
            }
        }
        $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['link_selectors_matched'] = $selectorMatches;
    }

    protected function transformNode($dom, $node, $removeStyles = false, $removeScripts = false, $useDbRules = self::MODE_HARDCODED, $isMobile = false)
    {
        // Delete <style> tags
        if ($removeStyles) {
            // Use 'descendant::', not '//style'. The node is a detached clone (parse() does
            // clone $node) whose ownerDocument is still the full page, so the absolute '//style'
            // matched/removed the PAGE's style tags while leaving the clone's own <style> blocks —
            // the ones actually serialized into SGE_WIDGET_CONTENT — untouched. 'descendant::'
            // scopes the query to the subtree we serialize.
            $styleTags = $dom->xpathQuery('descendant::style', $node);
            foreach ($styleTags as $styleTag) $styleTag->parentNode->removeChild($styleTag);

            // With the widget's own <style> blocks gone, the June 2026 AIO accordion's inline
            // collapse-hiding (display:none / visibility:hidden / opacity:0 / height:0) would still
            // hide the expanded answer when SGE_WIDGET_CONTENT is rendered without JS. Strip only
            // those declarations, preserving the rest of each element's inline style.
            $styledElements = $dom->xpathQuery('descendant-or-self::*[@style]', $node);
            foreach ($styledElements as $styledElement) {
                $cleaned = $this->stripHidingDeclarations($styledElement->getAttribute('style'));
                if ($cleaned === '') {
                    $styledElement->removeAttribute('style');
                } else {
                    $styledElement->setAttribute('style', $cleaned);
                }
            }
        }

        // Delete <script> tags
        if ($removeScripts) {
            // 'descendant::' for the same detached-clone reason as <style> above.
            $scriptTags = $dom->xpathQuery('descendant::script', $node);
            foreach ($scriptTags as $scriptTag) $scriptTag->parentNode->removeChild($scriptTag);
        }

        // Remove Google's jsl framework data-comments (<!--TgQPHd|[[…]]-->, <!--qkimaf …-->,
        // <!--BVUQsc …-->, etc.). They carry citation/source metadata, "about-this-result" request
        // tokens and structured [[null,…]] arrays — never answer content. Left in, they bloat the
        // snapshot and, when their delimiters get mangled (or a doubly-escaped mirror surfaces),
        // leak as literal "<!--TgQPHd|[[null,…]]-->" text inside the AIO, exposing internal/API data
        // to the user (ticket 869dg27m6). Comment nodes never render, so dropping the whole family
        // here is always safe. Ungated — applies to both the BASE and CONTENT variants.
        $frameworkComments = $dom->xpathQuery('descendant::comment()', $node);
        foreach ($frameworkComments as $comment) $comment->parentNode->removeChild($comment);

        // DOM cleanup rules remain hardcoded — they have mixed positional semantics:
        // rule[0] removes a style attribute, rules[1-3] remove elements entirely.
        // The rules are stored in DB for tracking/investigation but logic stays here.

        // Remove min-height from inline style attribute
        $maxHeightDivs = $dom->xpathQuery('descendant::div[@class="h7Tj7e"]', $node);
        foreach ($maxHeightDivs as $st) $st->removeAttribute('style');

        // Remove the "Show more" button (Afișează mai multe)
        $showMoreButton = $dom->xpathQuery('descendant::div[@jsname="rPRdsc"]', $node);
        foreach ($showMoreButton as $button) $button->parentNode->removeChild($button);

        // Remove the privacy notice text (Află mai multe, inclusiv detalii despre date și confidențialitate)
        $privacyNotice = $dom->xpathQuery('descendant::span[@jsname="q9irQd"]', $node);
        foreach ($privacyNotice as $notice) $notice->parentNode->removeChild($notice);

        // Remove the overlay div. 'descendant::' for the same detached-clone reason
        // as <style>/<script> above: $node is a clone whose ownerDocument is still
        // the full page, so an absolute '//div[...]' resolves against the whole
        // document and removes the PAGE's overlay divs - twice, once per pass -
        // while the clone's own overlay (the one that matters here) is reached
        // either way. Anything reading the DOM after the parse saw a mutated tree.
        $overlayDiv = $dom->xpathQuery('descendant::div[contains(@class, "RDmXvc")]', $node);
        foreach ($overlayDiv as $overlay) $overlay->parentNode->removeChild($overlay);

        // Return the node
        return $node;
    }

    /**
     * Remove only the "collapse-hiding" declarations from an inline style string, preserving
     * everything else. Returns the cleaned style (may be empty). Hiding declarations are:
     * display:none, visibility:hidden, opacity:0, height/max-height:0 (with or without unit),
     * and any non-none transform (the AIO accordion rotates/translates content into hiding).
     * Non-hiding values (height:auto, opacity:0.5, transform:none, etc.) and unrecognised
     * declarations are kept.
     */
    protected function stripHidingDeclarations($style)
    {
        $kept = [];
        foreach (explode(';', $style) as $declaration) {
            $declaration = trim($declaration);
            if ($declaration === '') {
                continue;
            }
            $parts = explode(':', $declaration, 2);
            if (count($parts) === 2) {
                $prop = strtolower(trim($parts[0]));
                $value = strtolower(trim($parts[1]));
                $isHiding =
                    ($prop === 'display' && $value === 'none') ||
                    ($prop === 'visibility' && $value === 'hidden') ||
                    ($prop === 'opacity' && preg_match('/^0(?:\.0+)?$/', $value)) ||
                    (($prop === 'height' || $prop === 'max-height') && preg_match('/^0(?:[a-z%]+)?$/', $value)) ||
                    ($prop === 'transform' && $value !== 'none' && $value !== '');
                if ($isHiding) {
                    continue;
                }
            }
            $kept[] = $declaration;
        }
        return implode('; ', $kept);
    }

    /**
     * Neutralize Google's AIO entrance-animation INITIAL state so the answer renders in its final
     * (revealed) form in a static, JS-less snapshot — in BOTH the styles-kept (SGE_WIDGET_BASE) and
     * styles-stripped (SGE_WIDGET_CONTENT) variants.
     *
     * The June 2026 layout hides/transforms each answer section via obfuscated CSS CLASSES — e.g.
     * .DHPVt{visibility:hidden}, .T6UJT{transform:rotate(135deg)} — defined in the widget's own
     * <style> blocks, which Google's JS clears on load. Class names randomize per response, so we
     * cannot match them by name; instead we read the widget's stylesheet, identify the single-class
     * selectors whose rule hides or transforms its target, and strip those class tokens off the
     * elements. Removing the class (not the declaration) clears every hiding mechanism that class
     * carries at once — visibility AND transform — so partial fixes like dropping visibility:hidden
     * while leaving the rotate behind cannot happen.
     */
    protected function neutralizeAnimationInitialState($dom, $node)
    {
        // 1) Collect class names whose own CSS rule hides or transforms the element.
        $hidingClasses = [];
        $styleTags = $dom->xpathQuery('descendant::style', $node);
        foreach ($styleTags as $styleTag) {
            // Only simple single-class rules ".Abc{...}". Compound/pseudo selectors (".X:has(~.Y)",
            // ".X:hover", ".X .Y") are skipped — they are conditional, not the unconditional
            // initial-state hiding we want to clear.
            if (!preg_match_all('/(?<![\w.#:>+~-])\.([A-Za-z0-9_-]+)\s*\{([^{}]*)\}/', $styleTag->textContent, $rules, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($rules as $rule) {
                $declaration = strtolower($rule[2]);
                // Deliberately NOT matching display:none here. visibility:hidden / opacity:0 /
                // transform are entrance-animation initial states (the element is laid out, just
                // invisible or moved) and revealing them yields the correct final answer. A
                // display:none CLASS is a general hiding utility that often hides genuine
                // alternates (collapsed duplicates, "About this result", device variants); the
                // blunt removeDisplayNoneFromAllElements() above was disabled for exactly that
                // over-reveal reason, so we don't resurrect it via class stripping.
                $hides =
                    preg_match('/visibility\s*:\s*hidden/', $declaration) ||
                    preg_match('/opacity\s*:\s*0(?:\.0+)?\s*(?:[;}!]|$)/', $declaration) ||
                    preg_match('/transform\s*:\s*(?!none)\S/', $declaration);
                if ($hides) {
                    $hidingClasses[$rule[1]] = true;
                }
            }
        }

        if (empty($hidingClasses)) {
            return;
        }

        // 2) Strip those class tokens from every element that carries them.
        $elements = $dom->xpathQuery('descendant-or-self::*[@class]', $node);
        foreach ($elements as $element) {
            $tokens = preg_split('/\s+/', trim($element->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY);
            $kept = array_values(array_filter($tokens, function ($token) use ($hidingClasses) {
                return !isset($hidingClasses[$token]);
            }));
            if (count($kept) === count($tokens)) {
                continue;
            }
            if (empty($kept)) {
                $element->removeAttribute('class');
            } else {
                $element->setAttribute('class', implode(' ', $kept));
            }
        }
    }

    /**
     * A /goto?url= href carries an encrypted token whose destination is not
     * recoverable offline (unlike /url?, whose destination is a query param).
     */
    protected static function isGotoRedirect($url)
    {
        return is_string($url) && strpos($url, '/goto?url=') !== false;
    }

    /**
     * 869f03u8a: a href that never left Google — an unresolved redirect
     * (/url?url=<protobuf blob>, /search?ibp=oshop, /goto?), or the search
     * property itself. Stored verbatim these become citation rows that shift
     * every real citation's aio_citations_rank down by one. Scoped to
     * [www.]google.<tld> on purpose: ads./admin./research.google and deep
     * about.google paths are real cited sources — don't widen this.
     */
    protected static function isGoogleInternalUrl($url)
    {
        if (!is_string($url) || $url === '') {
            return false;
        }

        // Still relative => relative to google.<tld>; no SERP citation is.
        if ($url[0] === '/') {
            return true;
        }

        if (!preg_match('~^https?://(?:www\.)?google\.[a-z.]{2,}(/[^?#]*)?~i', $url, $m)) {
            return false;
        }

        $path = isset($m[1]) ? $m[1] : '';
        if ($path === '' || $path === '/') {
            return true;
        }

        foreach (['/search', '/url', '/imgres', '/goto', '/shopping', '/travel'] as $internalPath) {
            if (strncmp($path, $internalPath, strlen($internalPath)) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * 869f03u8a: Google Shopping product cards inside the AIO citation strip.
     * These ARE legitimate citations whose source is Google, so normalise to an
     * absolute google.com URL instead of dropping — relative paths otherwise
     * resolve against app.seomonitor.com. Gate on the ibp=oshop query shape,
     * not the container class: the class churns, the product-viewer URL does not.
     * Distinct prds => distinct URLs, so the dedup below keeps both cards.
     */
    protected static function googleProductViewerUrl($url)
    {
        if (!is_string($url) || strpos($url, 'ibp=oshop') === false) {
            return null;
        }

        if (preg_match('~^https?://(?:www\.)?google\.[a-z.]{2,}/search\?~i', $url)) {
            return $url;
        }

        if (strncmp($url, '/search?', 8) === 0) {
            return 'https://www.google.com' . $url;
        }

        return null;
    }

    /**
     * On /goto SERP variants the citation card still renders the source's
     * origin URL (div.XVWGNd) and bare domain label (div.R8BTeb), so we
     * attribute the citation to its visible domain — the same trade-off the
     * organic MobileV7Goto/DesktopV3Goto fallback already makes. $query is an
     * xpath runner because callers hold different XPath objects ($dom vs a
     * temp-document DOMXPath).
     */
    protected function resolveGotoVisibleUrl(callable $query, \DOMNode $context)
    {
        // Climb from the anchor/cage toward the card, requiring exactly ONE
        // visible-URL element: more than one means we climbed past the card
        // boundary and would borrow a neighbouring citation's domain.
        $selectors = [
            'descendant::div[@class="XVWGNd"]' => function ($text) {
                return (strpos($text, 'http') === 0 && filter_var($text, FILTER_VALIDATE_URL)) ? $text : null;
            },
            'descendant::div[contains(concat(" ", normalize-space(@class), " "), " R8BTeb ")]' => function ($text) {
                // Bare domain label — require something host-shaped before prefixing a scheme
                return ($text !== '' && strpos($text, ' ') === false && strpos($text, '.') !== false)
                    ? 'https://' . $text
                    : null;
            },
        ];

        foreach ($selectors as $selector => $validate) {
            $node = $context;
            for ($level = 0; $level < 4 && $node instanceof \DOMElement; $level++, $node = $node->parentNode) {
                $hits = $query($selector, $node);
                if ($hits === false || !($hits instanceof \Traversable || $hits instanceof \DOMNodeList)) {
                    break;
                }
                if ($hits->length > 1) {
                    break;
                }
                if ($hits->length === 1) {
                    $resolved = $validate(trim($hits->item(0)->textContent));
                    if ($resolved !== null) {
                        return $resolved;
                    }
                    break;
                }
            }
        }

        return null;
    }

    /**
     * a.POYEld source cards have no XVWGNd/R8BTeb; the anchor's FIRST img is the faviconV2 whose url=
     * names the origin. First img only — a favicon-less card (YouTube) must not borrow the next one's.
     */
    protected function resolveGotoFaviconUrl($dom, \DOMNode $link)
    {
        $img = $dom->xpathQuery('(descendant::img)[1]', $link);
        if (!$img || $img->length === 0) {
            return null;
        }

        foreach (['data-src', 'src'] as $attr) {
            $origin = self::faviconOrigin(html_entity_decode((string) $img->item(0)->getAttribute($attr), ENT_QUOTES));
            if ($origin !== null) {
                return $origin;
            }
        }

        return null;
    }

    /**
     * Origin (scheme + host) named by the url= of a faviconV2 image URL; null for anything else.
     */
    protected static function faviconOrigin($src)
    {
        if (!is_string($src) || strpos($src, 'faviconV2?') === false) {
            return null;
        }
        parse_str((string) parse_url($src, PHP_URL_QUERY), $query);
        $origin = isset($query['url']) && is_string($query['url']) ? $query['url'] : '';

        return preg_match('~^https?://[^/?#\s]+~i', $origin, $m) && !self::isGoogleInternalUrl($m[0]) ? $m[0] : null;
    }

    /**
     * Google appends an accessibility suffix to the citation headline's
     * aria-label ("Six of the Very Best Running Shoes. Opens in new tab.").
     */
    public static function stripHeadlineSuffix($text)
    {
        $text = html_entity_decode(trim((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('~[\s.,]*opens in (a )?new tab\.?\s*$~iu', '', $text);

        return trim($text);
    }

    /**
     * Index of the citation HEADLINES on the page, built once per widget from
     * the raw page string (plain and JS-escaped copies alike):
     *   by_href: href (deep URL or /goto blob) => headline
     *   by_host: host without www. => headline, or false when several
     *            different headline cards share the host (ambiguous)
     *
     * Why an index and not the card itself: the citation anchors this parser
     * walks are the sources-carousel cards (li.LLtSOc > a.KEVENd, no
     * aria-label, only the R8BTeb host label). The headline is rendered on a
     * DIFFERENT surface — the sources-panel cards (a.vIWmYe, aria-label
     * "<headline>. Opens in new tab.") — whose /goto blobs differ per surface,
     * so the two can only be paired by an exact href (resolved pages) or,
     * failing that, by a host that appears exactly once among the headline
     * cards. A repeated host (three YouTube videos) stays headline-less: a
     * wrong headline would make the enrichment matcher pick the wrong page.
     *
     * `title` keeps carrying the site label on purpose: AioBrandMentionParserOUT
     * feeds it to the brand-mention prompt, and a headline there would read
     * brand names out of page titles (the 869e8j95u false-mention class).
     *
     * @var array{by_href: array<string,string>, by_host: array<string,string|false>}
     */
    protected $headlineIndex = ['by_href' => [], 'by_host' => []];

    /** @var array<string, string> CAES redirect token (40-char prefix) => deep URL */
    protected $redirectTokenUrls = [];

    /**
     * Google's own props for a redirect link: `<a href="/url?…url=CAES…">…</a><!--TgQPHd|||[["<deep url>",…`.
     * Since ~12-05 the payload may carry a key: `TgQPHd|||kB0Yic|[[…` (see aimcChipJson).
     * Read from the untouched page — the injected widget copy carries empty `[]` payloads. The
     * CAES token is per request, so it only joins within this page, never across captures.
     */
    protected function indexRedirectTokenPayloads($pageHtml)
    {
        $index = [];
        if (!is_string($pageHtml) || strpos($pageHtml, 'TgQPHd') === false) {
            return $index;
        }
        $page = str_replace(['\\x3c', '\\x3e', '\\x22', '\\u003d', '\\u0026', '\\/', '\\"'], ['<', '>', '"', '=', '&', '/', '"'], $pageHtml);
        if (!preg_match_all('~<!--TgQPHd[^|]{0,160}?\|\|\|\s*(?:[A-Za-z0-9_-]+\|)?\[\s*\[\s*(?:&quot;|")(https?://[^"\s]+?)(?:&quot;|")~', $page, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $index;
        }
        foreach ($matches as $match) {
            $offset = $match[0][1];
            $window = substr($page, max(0, $offset - 1500), min($offset, 1500));
            $open = strrpos($window, '<a ');
            // The payload must follow THIS anchor's plain text, only closing tags between. </a> is
            // optional: libxml drops it in the jsl.dh copy ("…>Brand\x3c!--TgQPHd…").
            if ($open === false || !preg_match('~^<a\b[^>]*\bhref="[^"]*?url=(CAES[\w-]{40})[^>]*>[^<]*(?:</a>)?(?:\s*</[a-z]+>)*\s*$~', substr($window, $open), $a)) {
                continue;
            }
            $url = str_replace('\\=', '=', html_entity_decode($match[1][0], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (!isset($index[$a[1]]) && filter_var($url, FILTER_VALIDATE_URL) && !self::isGoogleInternalUrl($url)) {
                $index[$a[1]] = $url;
            }
        }

        return $index;
    }

    /**
     * `<!--TgQPHd|||[["<uuid>",null,null,0,"<faviconV2 url>","<site name>",<n>,"<deep url>",…]]-->` inside the
     * aimc subtree of the untouched page. On pages that also have a sources panel every such URL is a parsed
     * citation, so the tuple is read as one; anything not matching the shape is skipped.
     */
    protected function processAimcSourceChips(\DOMDocument $originalDom, array &$urls, array &$data)
    {
        $comments = (new \DOMXPath($originalDom))->query('//*[@jsname="ZLxsqf" or @id="eKIzJc"]//*[@data-subtree="aimc"]//comment()[starts-with(., "TgQPHd|||")]');
        if (!$comments) {
            return;
        }
        foreach ($comments as $comment) {
            $json = self::aimcChipJson($comment->nodeValue);
            if ($json === null) {
                continue;
            }
            $tuple = json_decode($json, true);
            $tuple = isset($tuple[0]) && is_array($tuple[0]) ? $tuple[0] : null;
            if ($tuple === null || !isset($tuple[4], $tuple[7]) || !is_string($tuple[4]) || !is_string($tuple[7])
                || strpos($tuple[4], 'faviconV2') === false || !preg_match('~^https?://~', $tuple[7])) {
                continue;
            }
            $url = $this->cleanUrlHash($tuple[7]);
            if (!filter_var($url, FILTER_VALIDATE_URL) || self::isGoogleInternalUrl($url) || in_array($url, $urls)) {
                continue;
            }
            $urls[] = $url;
            $holder = $comment->parentNode;
            $data[NaturalResultType::SGE_WIDGET_LINKS][] = [
                'title' => isset($tuple[5]) && is_string($tuple[5]) ? $tuple[5] : '',
                'url' => $url,
                'html' => $holder ? $originalDom->saveHTML($holder) : '',
                'headline' => $this->headlineFor('', $url, ''),
                'domain_only' => false,
            ];
        }
    }

    /**
     * Citations of an aimc AIO whose links are `/goto?url=CAES…`, which cannot be decoded: the source is
     * attributed to its origin (domain_only). A chip shows one site and hides the rest in cards with the
     * same uuid, so a chip with cards yields its cards, and a chip without any yields its favicon origin.
     */
    protected function processAimcGotoChips(\DOMDocument $originalDom, $pageHtml, array &$urls, array &$data)
    {
        $chips = [];
        $cards = [];
        foreach ($this->aimcTuples($originalDom, $pageHtml) as $tuple) {
            if (!isset($tuple[0]) || !is_string($tuple[0])) {
                continue;
            }
            // An empty favicon is a chip that shows no site of its own: only its cards count.
            if (!isset($tuple[1]) && isset($tuple[4]) && is_string($tuple[4])) {
                if (!isset($chips[$tuple[0]])) {
                    $chips[$tuple[0]] = [
                        'title' => isset($tuple[5]) && is_string($tuple[5]) ? $tuple[5] : '',
                        'origin' => (string) self::faviconOrigin($tuple[4]),
                        'link' => isset($tuple[7]) && is_string($tuple[7]) ? $tuple[7] : '',
                        'headline' => null,
                    ];
                }
            } elseif (isset($tuple[1]) && is_array($tuple[1]) && isset($tuple[1][3], $tuple[1][5]) && is_string($tuple[1][3]) && is_string($tuple[1][5])) {
                // The page title belongs in headline; title stays the site label (869e8j95u).
                $title = isset($tuple[1][0]) && is_string($tuple[1][0]) ? trim($tuple[1][0]) : '';
                $cards[$tuple[0]][] = [
                    'title' => self::hostKey((string) parse_url($tuple[1][3], PHP_URL_HOST)),
                    'origin' => $tuple[1][3],
                    'link' => $tuple[1][5],
                    'headline' => $title !== '' ? $title : null,
                ];
            }
        }

        foreach ($chips as $uuid => $chip) {
            foreach (isset($cards[$uuid]) ? $cards[$uuid] : [$chip] as $source) {
                $domainOnly = false;
                $url = self::googleProductViewerUrl($source['link']);
                if ($url === null && preg_match('~^https?://~', $source['link']) && !self::isGoogleInternalUrl($source['link'])) {
                    $url = $this->cleanUrlHash($source['link']);
                }
                if ($url === null && preg_match('~^https?://[^/?#\s]+~i', $source['origin'], $m) && !self::isGoogleInternalUrl($m[0])) {
                    $url = $m[0];
                    $domainOnly = true;
                }
                if ($url === null || !filter_var($url, FILTER_VALIDATE_URL) || in_array($url, $urls)) {
                    continue;
                }
                if ($domainOnly) {
                    $this->gotoCitationLinksRecovered++;
                }
                $urls[] = $url;
                $data[NaturalResultType::SGE_WIDGET_LINKS][] = [
                    'title' => $source['title'],
                    'url' => $url,
                    'html' => '',
                    'headline' => $source['headline'] !== null ? $source['headline'] : $this->headlineFor($source['link'], $url, ''),
                    'domain_only' => $domainOnly,
                ];
            }
        }
    }

    /**
     * Source tuples of the aimc AIO in page order: from its comments, and from the jsl.dh() payloads that
     * fill elements inside it (most chips and cards arrive that way). AIOs inside People Also Ask are not
     * the page's AIO.
     */
    protected function aimcTuples(\DOMDocument $originalDom, $pageHtml)
    {
        $root = '//*[(@jsname="ZLxsqf" or @id="eKIzJc") and not(ancestor::*[contains(concat(" ", normalize-space(@class), " "), " related-question-pair ")])]//*[@data-subtree="aimc"]';
        $nodes = (new \DOMXPath($originalDom))->query($root . '//comment()[starts-with(., "TgQPHd|||")] | ' . $root . '//*[@id]');
        if (!$nodes || $nodes->length === 0) {
            return [];
        }

        $payloads = [];
        if (preg_match_all('~\[\{id:[\'"]([^\'"]+)[\'"]\},function\(\)\{(?:window\.)?jsl\.dh\(this\.id,([\'"])(.*?)\2\);?\}~s', $pageHtml, $calls, PREG_SET_ORDER)) {
            foreach ($calls as $call) {
                if (strpos($call[3], 'TgQPHd|||') !== false) {
                    $payloads[$call[1]] = $call[3];
                }
            }
        }

        $tuples = [];
        foreach ($nodes as $node) {
            $comments = [];
            if ($node instanceof \DOMComment) {
                $comments[] = $node->nodeValue;
            } elseif (isset($payloads[$node->getAttribute('id')])
                && preg_match_all('~<!--(TgQPHd\|\|\|.*?)-->~s', self::unescapeJsString($payloads[$node->getAttribute('id')]), $m)) {
                $comments = $m[1];
            }
            foreach ($comments as $comment) {
                $json = self::aimcChipJson($comment);
                $tuple = $json === null ? null : json_decode($json, true);
                if (isset($tuple[0]) && is_array($tuple[0])) {
                    $tuples[] = $tuple[0];
                }
            }
        }

        return $tuples;
    }

    /**
     * Exactly one level of JS string escaping. decodeJslHtml() also url-decodes and strips comments,
     * which breaks the JSON inside them.
     */
    protected static function unescapeJsString($value)
    {
        return (string) preg_replace_callback('~\\\\(?:x([0-9a-fA-F]{2})|u([0-9a-fA-F]{4})|(.))~s', function ($m) {
            if (isset($m[3])) {
                $controls = ['n' => "\n", 'r' => "\r", 't' => "\t"];

                return isset($controls[$m[3]]) ? $controls[$m[3]] : $m[3];
            }

            return (string) mb_chr(hexdec($m[1] !== '' ? $m[1] : $m[2]), 'UTF-8');
        }, $value);
    }

    /**
     * Cards behind a link chip: TgQPHd tuple [chip uuid, [title, snippet, favicon, origin, ?, link, ...]].
     * A /goto link cannot be decoded, so those cards are attributed to their origin (domain_only).
     */
    protected function processAimcChipCards(\DOMDocument $originalDom, array &$urls, array &$data)
    {
        $xpath = new \DOMXPath($originalDom);
        $subtree = '//*[@jsname="ZLxsqf" or @id="eKIzJc"]//*[@data-subtree="aimc"]';
        $chipUuids = [];
        foreach ($xpath->query($subtree . '//button[@data-amic="true"]/@data-icl-uuid') as $attribute) {
            $chipUuids[$attribute->nodeValue] = true;
        }
        if (empty($chipUuids)) {
            return;
        }

        foreach ($xpath->query($subtree . '//comment()[starts-with(., "TgQPHd|||")]') as $comment) {
            $json = self::aimcChipJson($comment->nodeValue);
            if ($json === null) {
                continue;
            }
            $tuple = json_decode($json, true);
            $tuple = isset($tuple[0]) && is_array($tuple[0]) ? $tuple[0] : null;
            if ($tuple === null || !isset($tuple[0], $tuple[1]) || !is_string($tuple[0]) || !isset($chipUuids[$tuple[0]]) || !is_array($tuple[1])) {
                continue;
            }

            $card = $tuple[1];
            $link = isset($card[5]) && is_string($card[5]) ? $card[5] : '';
            $origin = isset($card[3]) && is_string($card[3]) ? $card[3] : '';
            $domainOnly = false;
            $url = self::googleProductViewerUrl($link);
            if ($url === null) {
                if (preg_match('~^https?://~', $link) && !self::isGoogleInternalUrl($link)) {
                    $url = $this->cleanUrlHash($link);
                } elseif (preg_match('~^https?://~', $origin) && !self::isGoogleInternalUrl($origin)) {
                    $url = $this->cleanUrlHash($origin);
                    $domainOnly = true;
                } else {
                    continue;
                }
            }
            if (!filter_var($url, FILTER_VALIDATE_URL) || in_array($url, $urls)) {
                continue;
            }

            $title = isset($card[0]) && is_string($card[0]) ? $card[0] : '';
            $urls[] = $url;
            $holder = $comment->parentNode;
            $data[NaturalResultType::SGE_WIDGET_LINKS][] = [
                'title' => $title,
                'url' => $url,
                'html' => $holder ? $originalDom->saveHTML($holder) : '',
                'headline' => $this->headlineFor('', $url, $title),
                'domain_only' => $domainOnly,
            ];
        }
    }

    /**
     * JSON part of a `TgQPHd|||[[…]]` chip comment. Since ~12-11 Google may put a key between the
     * pipes and the payload (`TgQPHd|||kB0Yic|[[…]]`); null when the comment carries no tuple.
     */
    protected static function aimcChipJson($commentValue)
    {
        if (!preg_match('~^TgQPHd\|\|\|(?:[A-Za-z0-9_-]+\|)?(\[\[.*)$~s', $commentValue, $m)) {
            return null;
        }

        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    protected function redirectTokenUrl($href)
    {
        if (!is_string($href) || !preg_match('~url=(CAES[\w-]{40})~', $href, $m)) {
            return null;
        }

        return isset($this->redirectTokenUrls[$m[1]]) ? $this->redirectTokenUrls[$m[1]] : null;
    }

    protected function indexHeadlines($pageContent)
    {
        $index = ['by_href' => [], 'by_host' => []];
        if (!is_string($pageContent) || $pageContent === '' || stripos($pageContent, 'opens in') === false) {
            // Cheap pre-check: no headline card anywhere, skip the full-page pass.
            return $index;
        }

        // jsl.dh templates carry the same cards JS-escaped; fold them onto the plain form.
        $content = str_replace(['\\"', '\\/', '\\u003d', '\\u0026', "\\'"], ['"', '/', '=', '&', "'"], $pageContent);

        if (!preg_match_all(
            '~<a\b[^>]*\baria-label="([^"]*?)[\s.,]*opens in (?:a )?new tab\.?"[^>]*>~i',
            $content,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        )) {
            return $index;
        }

        foreach ($matches as $match) {
            $tag = $match[0][0];
            $headline = self::stripHeadlineSuffix($match[1][0]);
            if ($headline === '') {
                continue;
            }

            $href = preg_match('~\bhref="([^"]*)"~i', $tag, $hrefMatch) ? html_entity_decode($hrefMatch[1], ENT_QUOTES) : '';
            if ($href !== '' && !isset($index['by_href'][$href])) {
                $index['by_href'][$href] = $headline;
            }

            $host = '';
            if (strpos($href, 'http') === 0) {
                $host = (string) parse_url($href, PHP_URL_HOST);
            }
            if ($host === '') {
                // Unresolved cards: the favicon request in the same card names the site.
                $window = substr($content, $match[0][1], 3000);
                if (preg_match('~faviconV2\?url=(https?://[^&"\'\s]+)~i', $window, $faviconMatch)) {
                    $host = (string) parse_url($faviconMatch[1], PHP_URL_HOST);
                }
            }
            $host = self::hostKey($host);
            if ($host === '') {
                continue;
            }
            if (!isset($index['by_host'][$host])) {
                $index['by_host'][$host] = $headline;
            } elseif ($index['by_host'][$host] !== $headline) {
                $index['by_host'][$host] = false;
            }
        }

        return $index;
    }

    /**
     * Headline for one citation: a title-anchor aria-label on the anchor
     * itself wins, then an exact href hit (raw href or final URL), then the
     * host when it is unique among the headline cards. Null otherwise.
     */
    protected function headlineFor($rawHref, $url, $ariaLabel = '')
    {
        if (is_string($ariaLabel) && preg_match('~opens in (a )?new tab~i', $ariaLabel)) {
            $direct = self::stripHeadlineSuffix($ariaLabel);
            if ($direct !== '') {
                return $direct;
            }
        }

        foreach ([$rawHref, $url] as $key) {
            if (is_string($key) && $key !== '' && isset($this->headlineIndex['by_href'][$key])) {
                return $this->headlineIndex['by_href'][$key];
            }
        }

        $host = self::hostKey(is_string($url) ? (string) parse_url($url, PHP_URL_HOST) : '');
        if ($host !== '' && !empty($this->headlineIndex['by_host'][$host])) {
            return $this->headlineIndex['by_host'][$host];
        }

        return null;
    }

    protected static function hostKey($host)
    {
        $host = strtolower(trim((string) $host));

        return preg_replace('~^www\d*\.~', '', $host);
    }

    private function processLinkElements($dom, $elements, &$urls, &$data, $sourceCards = false) {
        foreach ($elements as $cage) {
            // Skip if node has been removed from DOM
            if (!$cage->parentNode) {
                continue;
            }

            try {
                $link = $dom->xpathQuery('descendant::a', $cage)->item(0);
                if (empty($link)) {
                    $link = $cage;
                }

                $title = $link->getAttribute('aria-label');
                if (empty($title)) {
                    $titleElements = $dom->xpathQuery('descendant::*[@class="mNme1d tNxQIb"]', $cage);
                    if ($titleElements && $titleElements->length > 0) {
                        $title = $titleElements->item(0)->textContent;
                    } else {
                        $title = $cage->textContent;
                    }
                }

                $rawHref = $link->getAttribute('href');

                $url = \SM_Rank_Service::getUrlFromGoogleTranslate($rawHref);

                // Clean URL hash to improve unique page identification
                $url = $this->cleanUrlHash($url);

                $domainOnly = false;
                $tokenUrl = $sourceCards ? $this->redirectTokenUrl($rawHref) : null;
                if ($tokenUrl !== null) {
                    $url = $this->cleanUrlHash($tokenUrl);
                } elseif (self::isGotoRedirect($url)) {
                    $resolved = $this->resolveGotoVisibleUrl(function ($expr, $ctx) use ($dom) {
                        return $dom->xpathQuery($expr, $ctx);
                    }, $cage);
                    if ($resolved === null && $sourceCards) {
                        $resolved = $this->resolveGotoFaviconUrl($dom, $link);
                    }
                    if ($resolved === null) {
                        // Storing the encrypted blob would create a phantom
                        // csn_site ('goto') row — an absent link loses less.
                        $this->gotoCitationLinksDropped++;
                        continue;
                    }
                    $this->gotoCitationLinksRecovered++;
                    $url = $resolved;
                    $domainOnly = true;
                }

                $productViewer = self::googleProductViewerUrl($url);
                if ($productViewer !== null) {
                    $url = $productViewer;
                    $domainOnly = false;
                } elseif (self::isGoogleInternalUrl($url)) {
                    $this->googleInternalLinksDropped++;
                    continue;
                }

                // An empty href (the ZZh6Vb placeholder <li>) is no citation, and would keep the
                // empty-only fallbacks above from running.
                if (in_array($url, $urls) || $url === '') {
                    continue;
                }

                $urls[] = $url;

                $data[NaturalResultType::SGE_WIDGET_LINKS][] = [
                    'title' => $title,
                    'url' => $url,
                    'html' => $cage->ownerDocument->saveHTML($cage),
                    'headline' => $this->headlineFor($rawHref, $url, $link->getAttribute('aria-label')),
                    'domain_only' => $domainOnly,
                ];
            } catch (\Exception $e) {
                // Skip this element if any DOM operation fails
                continue;
            }
        }
    }

    private function processScriptElements($dom, array &$urls, array &$data)
    {
        $xpath = new \DOMXPath($dom);
        $scripts = $xpath->query('//script[contains(., "//' . parse_url($urls[0], PHP_URL_HOST) . '") and contains(.,"AI Overview")]/text()');

        if ($scripts->length > 0) {
            $scriptContent = $scripts[0]->nodeValue;

            // Find section with AI Overview, with variable spacing around the marker and surrounding quotes
            $overviewRegex = '/data-fburl="([^"#]*)(?:#:~:text=([^"&]*))?"/Uis';

            if (preg_match_all($overviewRegex, stripcslashes($scriptContent), $overviewMatches)) {
                foreach ($overviewMatches[1] as $key => $url) {
                    if (in_array($url, $urls)) {
                        continue;
                    }

                    $urls[] = $url;
                    $title = rawurldecode($overviewMatches[2][$key]); // TODO: Maybe detect this, too?
                    $data[NaturalResultType::SGE_WIDGET_LINKS][] = [
                        'title' => $title,
                        'url' => $url,
                        'html' => '',
                        'headline' => null,
                        'domain_only' => false,
                    ];
                }
            } else {
                // TODO: Maybe log?
            }
        } else {
            // TODO: Maybe log?
        }
    }

    private function processMagiFeature($originalDom, array &$urls, array &$data)
    {
        $scriptContent = $originalDom->saveHTML();

        // This regex looks for array patterns that start with "MAGI_FEATURE"
        // It handles the specific format of these arrays
        $magiFeaturePattern = '/\],\"C[a-zA-Z0-9]{5}[^:]*:.*\["MAGI_FEATURE".*\[null,1,(\[[^[]*\])/Uis';

        // Extract all arrays that match our pattern
        preg_match_all($magiFeaturePattern, $scriptContent, $foundArrays);
        $magiFeatureArrays = $foundArrays[1] ?? [];

        // Extract URLs from the MAGI_FEATURE arrays
        $urlPattern = '/(https?:\/\/[^\s"\',]+)/';
        $extractedUrls = [];

        foreach ($magiFeatureArrays as $json) {
            $array = json_decode($json, true);

            if (empty($array)) {
                continue;
            }

            if (!isset($array[4]) || !isset($array[6])) {
                continue;
            }

            $title = $array[4];
            $url = $array[6];

            // Clean URL hash to improve unique page identification
            $url = $this->cleanUrlHash($url);

            if (in_array($url, $urls)) {
                continue;
            }

            $urls[] = $url;
            $data[NaturalResultType::SGE_WIDGET_LINKS][] = [
                'title' => $title,
                'url' => $url,
                'html' => '',
                // MAGI records carry a resolved URL and no card anchor.
                'headline' => null,
                'domain_only' => false,
            ];
        }
    }

    /**
     * Enrich content with data that would normally be loaded on click
     * by looking for elements with class 'bsmXxe', fetching their 'id' value,
     * and looking for 'window.jsl.dh()' calls with matching IDs
     * Recursively processes newly added content for additional bsmXxe elements
     */
    protected function enrichContentWithDynamicData($dom, $node, $originalDom)
    {
        // Get the original DOM content as string to search for jsl.dh() calls
        $originalContent = $originalDom->saveHTML();

        // Extract all jsl.dh() calls from the original content
        $jslCalls = $this->extractJslDhCalls($originalContent);

        // Track for diagnostics
        $this->jslDhCallsCount = count($jslCalls);

        // Process bsmXxe elements recursively
        $this->processBsmXxeElementsRecursively($dom, $node, $jslCalls, []);
    }

    /**
     * Recursively process all elements with IDs that have matching jsl.dh calls within the node
     * @param GoogleDom $dom
     * @param \DomElement $node
     * @param array $jslCalls All available jsl.dh calls
     * @param array $processedIds Track processed IDs to avoid infinite loops
     */
    protected function processBsmXxeElementsRecursively($dom, $node, $jslCalls, $processedIds)
    {
        // Find all elements with IDs within the node
        $elementsWithIds = $dom->xpathQuery('descendant::*[@id]', $node);

        if ($elementsWithIds->length === 0) {
            return;
        }

        $newlyProcessedIds = [];

        // Process each element with an ID
        foreach ($elementsWithIds as $element) {
            $elementId = $element->getAttribute('id');

            if (empty($elementId) || in_array($elementId, $processedIds)) {
                continue;
            }

            // Look for matching jsl.dh() call
            if (isset($jslCalls[$elementId])) {
                // Google now also server-renders many of these blocks and ships the jsl.dh()
                // payload for hydration only. Injecting on top appended a second copy (13-33% of
                // the widget), and the server-rendered copy is the more faithful one
                // (decodeJslHtml()'s urldecode turns "+" into " "). So: fill empty targets, and
                // replace a target only when the payload carries clearly more text (a partial
                // server render) - replacing is what jsl.dh() does in the browser.
                $existingLength = $this->visibleTextLength($dom, $element);
                if ($existingLength === 0) {
                    $this->injectHtmlContent($dom, $element, $jslCalls[$elementId]);
                } elseif (self::textLength($jslCalls[$elementId]) > $existingLength * 1.1 + 20) {
                    while ($element->firstChild) {
                        $element->removeChild($element->firstChild);
                    }
                    $this->injectHtmlContent($dom, $element, $jslCalls[$elementId]);
                    // The removed children may still be in $elementsWithIds (a snapshot); touching
                    // them warns "Couldn't fetch DomElement". Stop here and let the recursive pass
                    // re-query the tree.
                    $newlyProcessedIds[] = $elementId;
                    break;
                }
                $newlyProcessedIds[] = $elementId;
            }
        }

        // If we processed any new IDs, recursively check for more elements with IDs
        if (!empty($newlyProcessedIds)) {
            $updatedProcessedIds = array_merge($processedIds, $newlyProcessedIds);
            $this->processBsmXxeElementsRecursively($dom, $node, $jslCalls, $updatedProcessedIds);
        }
    }

    /**
     * Extract window.jsl.dh() calls from HTML content
     * Returns array with ID as key and HTML content as value
     */
    protected function extractJslDhCalls($htmlContent)
    {
        $jslCalls = [];

        // Pattern 1: Direct jsl.dh('id', 'html') calls
        $pattern1 = '/jsl\.dh\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*[\'"](.*)[\'"]\);/U';

        if (preg_match_all($pattern1, $htmlContent, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $id = $match[1];
                $htmlData = $match[2];

                // URL decode and handle escaped characters
                $decodedHtml = $this->decodeJslHtml($htmlData);

                if (!empty($decodedHtml)) {
                    $jslCalls[$id] = $decodedHtml;
                }
            }
        }

        // Pattern 2: [{id:'__ID__'},function(){jsl.dh(this.id, "__CONTENT__")}] calls.
        // Double-quote-delimited payloads. Left exactly as-is — the content matcher [^']* with the
        // "<quote>)" anchor correctly handles double-quoted bodies even when they contain bare,
        // unescaped double quotes mid-content (e.g. data-src=\""), which a strict quoted-string
        // token would choke on. Do not "tighten" this without re-running the AIO fixtures.
        $pattern2 = '/\[{id:[\'"]([^\'"]+)[\'"]},function\(\){(?:window\.)?jsl\.dh\(this\.id,[\'"]([^\']*)[\'"]\)/';

        if (preg_match_all($pattern2, $htmlContent, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $id = $match[1];
                $htmlData = $match[2];

                // URL decode and handle escaped characters
                $decodedHtml = $this->decodeJslHtml($htmlData);

                if (!empty($decodedHtml)) {
                    $jslCalls[$id] = $decodedHtml;
                }
            }
        }

        // Pattern 3: single-quote-delimited wrapper payloads — jsl.dh(this.id,'__CONTENT__');}
        //
        // The new AI Overview layout delivers the full expanded answer in SINGLE-quote-delimited
        // blocks (ids like "sdh_*", up to ~280KB), with interior single quotes escaped as \'.
        // Pattern 2's [^']* stops at the first interior single quote, so these blocks were silently
        // dropped — losing the entire expanded AIO body. This is purely ADDITIVE: it never touches
        // an id already captured above (isset guard), so the double-quote path is unchanged.
        //
        // The body can contain bare quotes of either kind, so we anchor on the wrapper's real
        // terminator — the closing quote followed by ");}" (the jsl.dh statement + function close)
        // — and match lazily. /s lets the body span newlines.
        $pattern3 = '/\[{id:[\'"]([^\'"]+)[\'"]},function\(\){(?:window\.)?jsl\.dh\(this\.id,\'(.*?)\'\);?\}/s';

        if (preg_match_all($pattern3, $htmlContent, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $id = $match[1];
                if (isset($jslCalls[$id])) {
                    continue;
                }

                // URL decode and handle escaped characters
                $decodedHtml = $this->decodeJslHtml($match[2]);

                if (!empty($decodedHtml)) {
                    $jslCalls[$id] = $decodedHtml;
                }
            }
        }

            return $jslCalls;
    }

    /**
     * Decode and clean HTML content from jsl.dh() calls
     */
    protected function decodeJslHtml($encodedHtml)
    {
        // Handle JavaScript string escaping (e.g., \x3c becomes <)
        $decoded = preg_replace_callback('/\\\\x([0-9a-fA-F]{2})/', function($matches) {
            return chr(hexdec($matches[1]));
        }, $encodedHtml);

        // Handle Unicode escapes (e.g., \u021b becomes ț)
        $decoded = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function($matches) {
            $codepoint = hexdec($matches[1]);
            return mb_chr($codepoint, 'UTF-8');
        }, $decoded);

        // Handle other common JavaScript escapes
        $decoded = str_replace(['\\"', "\\'", '\\\\'], ['"', "'", '\\'], $decoded);

        // Handle URL-encoded characters (e.g., %C8%9B becomes ț, %C3%AE becomes î)
        $decoded = urldecode($decoded);

        // Handle potential double-encoding or HTML entity issues
        $decoded = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Repair Google's malformed inline-math blocks at the STRING level, before any DOM parse.
        // Each value (≥30, ~271 …) ships as <div data-xpm-copy-root><img data-xpm-latex="\ge 30">
        // <div opacity:0.001><math>…</math></div><svg><text>…</text></svg> with the foreign
        // <math>/<svg>/<mo> tags LEFT UNCLOSED. libxml (unlike a browser) then nests every following
        // answer section inside that unclosed <math> — hidden by the opacity:0.001 mirror and
        // deletable as one node. Collapsing the block to its plain symbol here avoids the mis-nest.
        $decoded = $this->cleanInlineMath($decoded);

        // A doubly-escaped jsl framework comment (the mirror nested inside a TgQPHd data block)
        // is only decoded once here, so it surfaces as LITERAL "\x3c!--…-->" text rather than a
        // real comment node — out of reach of the DOM comment strip in transformNode(). Remove the
        // leaked escaped form at the string level so it never renders in the AIO (ticket 869dg27m6).
        $decoded = $this->stripLeakedComments($decoded);

        // Fix common Romanian diacritic encoding issues
        $decoded = str_replace([
            'Ã¢', 'Ã¡', 'Ã ', 'Ã£', 'Ã¤', 'Ã¦', 'Ã§', 'Ã¨', 'Ã©', 'Ã«', 'Ã¬', 'Ã­', 'Ã¯',
            'Ã±', 'Ã²', 'Ã³', 'Ã´', 'Ã¶', 'Ã¸', 'Ã¹', 'Ã»', 'Ã¼', 'Ã½', 'Ã¿',
            'Ã€', 'Ã‚', 'Ãƒ', 'Ã„', 'Ã…', 'Ã†', 'Ã‡', 'Ãˆ', 'Ã‰', 'ÃŠ', 'Ã‹', 'ÃŒ', 'ÃŽ',
            'Ã\'', 'Ã\'', 'Ã"', 'Ã"', 'Ã•', 'Ã–', 'Ã˜', 'Ã™', 'Ãš', 'Ã›', 'Ãœ', 'Ãž'
        ], [
            'â', 'á', 'à', 'ã', 'ä', 'æ', 'ç', 'è', 'é', 'ë', 'ì', 'í', 'ï',
            'ñ', 'ò', 'ó', 'ô', 'ö', 'ø', 'ù', 'û', 'ü', 'ý', 'ÿ',
            'À', 'Â', 'Ã', 'Ä', 'Å', 'Æ', 'Ç', 'È', 'É', 'Ê', 'Ë', 'Ì', 'Î',
            'Ñ', 'Ò', 'Ó', 'Ô', 'Õ', 'Ö', 'Ø', 'Ù', 'Ú', 'Û', 'Ü', 'Þ'
        ], $decoded);

        // Specific fixes for Romanian diacritics
        $decoded = str_replace([
            'Ã¢', 'Ã¤', 'Ã¢', 'Ã®', 'Ã¯', 'Ã¡', 'Ã ', 'Ã£',
            'Ã‚', 'Ã„', 'Ã‚', 'ÃŽ', 'Ã', 'Ã\'', 'Ã€', 'Ãƒ'
        ], [
            'â', 'ă', 'â', 'î', 'ï', 'á', 'à', 'ã',
            'Â', 'Ă', 'Â', 'Î', 'Í', 'Ó', 'À', 'Ã'
        ], $decoded);

        return $decoded;
    }

    /**
     * Inject HTML content into an element
     */
    protected function injectHtmlContent($dom, $element, $htmlContent)
    {
        try {
            // Convert bsmXxe div element to li element with K3KsMc class if needed
//            $element = $this->convertBsmXxeElementToLi($element);

            // Remove display:none style from the target element
            //$this->removeDisplayNoneFromElement($element);

            // Remove display:none styles before injecting
            $htmlContent = $this->removeDisplayNoneStyles($htmlContent);

            // Process HTML to add required elements and classes
            $htmlContent = $this->processHtmlForInjection($htmlContent);

            // Create a temporary document to parse the HTML
            $tempDoc = new \DOMDocument('1.0', 'UTF-8');

            // Wrap content in a div to ensure proper parsing
            $wrappedContent = '<div>' . $htmlContent . '</div>';
            $tempDoc->loadHTML('<?xml encoding="UTF-8">' . $wrappedContent, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);

            // Get the wrapper div and process its children
            $wrapperDiv = $tempDoc->documentElement;
            if ($wrapperDiv && $wrapperDiv->hasChildNodes()) {
                // Import and append the nodes to the target element
                foreach ($wrapperDiv->childNodes as $childNode) {
                    $importedNode = $element->ownerDocument->importNode($childNode, true);
                    $element->appendChild($importedNode);
                }
            }
        } catch (\Exception $e) {
            // If parsing fails, insert as text content to avoid breaking the document
            $element->textContent = strip_tags($htmlContent);
        }
    }

    /**
     * Process AIO links from window.jsl.dh() calls
     * Find the first ID before data-subtree="msc" and inject the AIO content
     * Then remove AIO links from MSC section
     * Following the same pattern as enrichContentWithDynamicData()
     */
    protected function enrichAioLinksFromDynamicData($dom, $node, $originalDom, &$urls, &$data, $useDbRules = self::MODE_HARDCODED, $isMobile = false)
    {
        // Get the original DOM content as string to search for patterns
        $originalContent = $originalDom->saveHTML();

        // Find the first ID before data-subtree="msc" using regex
        $aioId = $this->findFirstIdBeforeMsc($originalContent);

        if (empty($aioId)) {
            return;
        }

        // Track that we found the AIO ID for diagnostics
        $this->aioIdFound = true;

        // Extract all jsl.dh() calls from the original content
        $jslCalls = $this->extractJslDhCalls($originalContent);

        // Check if we have the AIO content for this ID
        if (!isset($jslCalls[$aioId])) {
            return;
        }

        // Find the MSC element where we'll inject the content
        $mscElements = $dom->xpathQuery('descendant::*[@data-subtree="msc"]', $node);

        if ($mscElements->length === 0) {
            return;
        }

        $mscElement = $mscElements->item(0);
        $htmlContent = $jslCalls[$aioId];

        // Clear the MSC element's current content
        while ($mscElement->hasChildNodes()) {
            $mscElement->removeChild($mscElement->firstChild);
        }

        // Remove display:none style from the MSC element if present
        if ($mscElement->hasAttribute('style')) {
            $style = $mscElement->getAttribute('style');
            $newStyle = preg_replace('/display\s*:\s*none\s*;?/i', '', $style);
            $newStyle = trim($newStyle);

            if (empty($newStyle)) {
                $mscElement->removeAttribute('style');
            } else {
                $mscElement->setAttribute('style', $newStyle);
            }
        }

        // Inject HTML content into the MSC element
        $this->injectHtmlContent($dom, $mscElement, $htmlContent);

        // Parse the HTML content to extract AIO links
        $aioLinks = $this->extractAioLinksFromHtml($htmlContent, $useDbRules, $isMobile);

        foreach ($aioLinks as $aioLink) {
            $url = $aioLink['url'];
            $title = $aioLink['title'];

            // Clean URL hash to improve unique page identification
            $url = $this->cleanUrlHash($url);

            // Skip if URL is empty or already processed
            if (empty($url) || in_array($url, $urls)) {
                continue;
            }

            $urls[] = $url;
            $data[NaturalResultType::SGE_WIDGET_LINKS][] = [
                'title' => $title,
                'url' => $url,
                'html' => '',
                'headline' => isset($aioLink['headline']) ? $aioLink['headline'] : null,
                'domain_only' => !empty($aioLink['domain_only']),
            ];
        }
    }

    /**
     * Extract AIO links from HTML content
     * Look for anchor tags with the specific AIO link class "KEVENd"
     */
    protected function extractAioLinksFromHtml($htmlContent, $useDbRules = self::MODE_HARDCODED, $isMobile = false)
    {
        $links = [];

        $aioLinkXpath = '//a[@class="KEVENd"][@href]';

        if ($useDbRules === self::MODE_DATABASE || $useDbRules === self::MODE_CANDIDATE_TESTING) {
            $featurePrefix = self::getFeatureName($isMobile);
            $dbRules = $this->getChildFeatureRules($featurePrefix . '_aio_link_class', $useDbRules);

            if (!empty($dbRules)) {
                $aioLinkXpath = implode(' | ', $dbRules);
            }
        }

        try {
            // Create a temporary document to parse the HTML
            $tempDoc = new \DOMDocument('1.0', 'UTF-8');
            $tempDoc->loadHTML('<?xml encoding="UTF-8">' . $htmlContent, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);

            $xpath = new \DOMXPath($tempDoc);

            // Look for anchor tags with the AIO link selector
            $anchorTags = $xpath->query($aioLinkXpath);

            foreach ($anchorTags as $anchor) {
                $href = $anchor->getAttribute('href');
                $title = $anchor->getAttribute('aria-label');

                // If no aria-label, try to get title from text content
                if (empty($title)) {
                    $title = trim($anchor->textContent);
                }

                // Process the URL through Google's translation service
                $url = \SM_Rank_Service::getUrlFromGoogleTranslate($href);

                // Clean URL hash to improve unique page identification
                $url = $this->cleanUrlHash($url);

                // Skip invalid URLs
                if (empty($url) || $url === '#' || strpos($url, 'javascript:') === 0) {
                    continue;
                }

                $domainOnly = false;
                if (self::isGotoRedirect($url)) {
                    $resolved = $this->resolveGotoVisibleUrl(function ($expr, $ctx) use ($xpath) {
                        return $xpath->query($expr, $ctx);
                    }, $anchor);
                    if ($resolved === null) {
                        // In-answer inline anchors have no visible-URL sibling;
                        // dropping them loses nothing the citation cards don't carry.
                        $this->gotoCitationLinksDropped++;
                        continue;
                    }
                    $this->gotoCitationLinksRecovered++;
                    $url = $resolved;
                    $domainOnly = true;
                }

                $productViewer = self::googleProductViewerUrl($url);
                if ($productViewer !== null) {
                    $url = $productViewer;
                    $domainOnly = false;
                } elseif (self::isGoogleInternalUrl($url)) {
                    $this->googleInternalLinksDropped++;
                    continue;
                }

                $links[] = [
                    'url' => $url,
                    'title' => $title,
                    'headline' => $this->headlineFor($href, $url, $anchor->getAttribute('aria-label')),
                    'domain_only' => $domainOnly,
                ];
            }

        } catch (\Exception $e) {
            // If parsing fails, fall back to regex extraction
            $this->extractAioLinksWithRegex($htmlContent, $links);
        }

        return $links;
    }

    /**
     * Fallback method to extract AIO links using regex when DOM parsing fails
     */
    protected function extractAioLinksWithRegex($htmlContent, &$links)
    {
        // Regex pattern to match anchor tags with class="KEVENd" specifically
        $anchorPattern = '/<a\s+[^>]*class=["\']KEVENd["\'][^>]*href=["\']([^"\']+)["\'][^>]*(?:aria-label=["\']([^"\']*)["\'])?[^>]*>(.*?)<\/a>/is';

        if (preg_match_all($anchorPattern, $htmlContent, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $href = $match[1][0];
                $ariaLabel = isset($match[2][0]) ? $match[2][0] : '';
                $textContent = isset($match[3][0]) ? strip_tags($match[3][0]) : '';

                // Use aria-label if available, otherwise use text content
                $title = !empty($ariaLabel) ? $ariaLabel : trim($textContent);

                // The pattern only captures aria-label when it FOLLOWS href; on
                // real markup it usually precedes it, so for the HEADLINE lookup
                // read it from the whole tag. Never fed into $title, which must
                // keep its site-label semantics (brand-mention prompt input).
                $headlineLabel = $ariaLabel;
                if ($headlineLabel === '' && preg_match('/aria-label=["\']([^"\']*)["\']/i', $match[0][0], $ariaMatch)) {
                    $headlineLabel = $ariaMatch[1];
                }

                // Process the URL through Google's translation service
                $url = \SM_Rank_Service::getUrlFromGoogleTranslate($href);

                // Clean URL hash to improve unique page identification
                $url = $this->cleanUrlHash($url);

                // Skip invalid URLs
                if (empty($url) || $url === '#' || strpos($url, 'javascript:') === 0) {
                    continue;
                }

                $domainOnly = false;
                if (self::isGotoRedirect($url)) {
                    // No DOM here — the card renders the visible origin URL
                    // (div.XVWGNd) AFTER its anchor and before the next card's
                    // anchor, so a bounded forward search stays inside the card.
                    $resolved = null;
                    $segment = substr($htmlContent, $match[0][1], 4000);
                    if (preg_match('/class=["\'][^"\']*XVWGNd[^"\']*["\'][^>]*>([^<]+)</', $segment, $visibleMatch)) {
                        $candidate = trim(html_entity_decode($visibleMatch[1], ENT_QUOTES));
                        if (strpos($candidate, 'http') === 0 && filter_var($candidate, FILTER_VALIDATE_URL)) {
                            $resolved = $candidate;
                        }
                    }
                    if ($resolved === null) {
                        $this->gotoCitationLinksDropped++;
                        continue;
                    }
                    $this->gotoCitationLinksRecovered++;
                    $url = $resolved;
                    $domainOnly = true;
                }

                $productViewer = self::googleProductViewerUrl($url);
                if ($productViewer !== null) {
                    $url = $productViewer;
                    $domainOnly = false;
                } elseif (self::isGoogleInternalUrl($url)) {
                    $this->googleInternalLinksDropped++;
                    continue;
                }

                $links[] = [
                    'url' => $url,
                    'title' => $title,
                    // index keys are entity-decoded; the regex href is raw
                    'headline' => $this->headlineFor(html_entity_decode($href, ENT_QUOTES), $url, $headlineLabel),
                    'domain_only' => $domainOnly,
                ];
            }
        }
    }

    /**
     * Find the first ID that appears before data-subtree="msc" in the content
     */
    protected function findFirstIdBeforeMsc($originalContent)
    {
        preg_match('/data-subtree="msc"/', $originalContent, $matches, PREG_OFFSET_CAPTURE);

        if (empty($matches)) {
            preg_match('/data-subtree="mfc"/', $originalContent, $matches, PREG_OFFSET_CAPTURE);
        }

        // Find the position of data-subtree="msc"
        if (empty($matches)) {
            return null;
        }

        $mscPosition = $matches[0][1];

        // Look backwards from the msc position to find the first ID pattern
        // Search in a reasonable area before the msc marker (e.g., 10,000 characters)
        $searchStart = max(0, $mscPosition - 10000);
        $searchArea = substr($originalContent, $searchStart, $mscPosition - $searchStart);

        // Find all ID patterns in the search area, working backwards
        if (preg_match_all('/_[a-zA-Z0-9_-]+_\d+/', $searchArea, $idMatches, PREG_OFFSET_CAPTURE)) {
            // Get the last match (closest to msc position)
            $lastMatch = end($idMatches[0]);
            $potentialId = $lastMatch[0];

            // Verify this ID has a corresponding jsl.dh() call with AIO content
            if ($this->isAioJslId($originalContent, $potentialId)) {
                return $potentialId;
            }
        }

        return null;
    }

    /**
     * Check if a specific ID corresponds to an AIO jsl.dh() call
     */
    protected function isAioJslId($originalContent, $id)
    {
        // Look for jsl.dh() call with this ID
        if (preg_match('/jsl\.dh\(\s*[\'"]' . preg_quote($id, '/') . '[\'"]\s*,\s*[\'"](.*)[\'"]\);}\)\(\);/U', $originalContent, $match)) {
            $content = $match[1];

            // Decode the content to check for AIO indicators
            $decodedContent = $this->decodeJslHtml($content);

            // Check for the specific AIO pattern: jscontroller="g4PEk" AND class="LLtSOc"
            return (strpos($decodedContent, 'jscontroller="g4PEk"') !== false &&
                    strpos($decodedContent, 'class="LLtSOc"') !== false);
        }

        return false;
    }


    /**
     * Remove display:none styles from HTML content
     */
    protected function removeDisplayNoneStyles($htmlContent)
    {
        // Remove inline style display:none with various spacing patterns
        $patterns = [
            // Remove style="display:none" and similar patterns
            '/style\s*=\s*["\']\s*display\s*:\s*none\s*;?\s*["\']/',
            // Remove style="...display:none..." keeping other styles
            '/display\s*:\s*none\s*;?/',
            // Remove empty style attributes that might be left
            '/style\s*=\s*["\']\s*["\']/',
        ];

        foreach ($patterns as $pattern) {
            $htmlContent = preg_replace($pattern, '', $htmlContent);
        }

        // Also handle cases where display:none might be in CSS classes
        // by parsing the DOM and removing the style
        try {
            $tempDoc = new \DOMDocument('1.0', 'UTF-8');
            @$tempDoc->loadHTML('<?xml encoding="UTF-8"><div>' . $htmlContent . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);

            $xpath = new \DOMXPath($tempDoc);
            // Find all elements with style attributes
            $elements = $xpath->query('//*[@style]');

            foreach ($elements as $elem) {
                $style = $elem->getAttribute('style');
                // Remove display:none from the style
                $newStyle = preg_replace('/display\s*:\s*none\s*;?/i', '', $style);
                $newStyle = trim($newStyle);

                if (empty($newStyle)) {
                    $elem->removeAttribute('style');
                } else {
                    $elem->setAttribute('style', $newStyle);
                }
            }

            // Get the cleaned HTML (remove the wrapper div we added)
            $cleanedHtml = '';
            $wrapper = $tempDoc->documentElement;
            if ($wrapper) {
                foreach ($wrapper->childNodes as $child) {
                    $cleanedHtml .= $tempDoc->saveHTML($child);
                }
            }

            return $cleanedHtml ?: $htmlContent;

        } catch (\Exception $e) {
            // If DOM parsing fails, return with basic regex cleaning
            return $htmlContent;
        }
    }

    /**
     * Remove display:none style from a DOM element
     */
    protected function removeDisplayNoneFromElement($element)
    {
        if ($element->hasAttribute('style')) {
            $style = $element->getAttribute('style');
            $newStyle = preg_replace('/display\s*:\s*none\s*;?/i', '', $style);
            $newStyle = trim($newStyle);

            if (empty($newStyle)) {
                $element->removeAttribute('style');
            } else {
                $element->setAttribute('style', $newStyle);
            }
        }
    }

    /**
     * Remove display:none styles from all elements within the given node
     */
    protected function removeDisplayNoneFromAllElements($dom, $node)
    {
        // Find all elements with style attributes within the node
        $elementsWithStyles = $dom->xpathQuery('descendant::*[@style]', $node);

        foreach ($elementsWithStyles as $element) {
            $this->removeDisplayNoneFromElement($element);
        }
    }

    /**
     * Hide a specific element by ID if it exists
     */
    protected function hideElementById($dom, $node, $elementId)
    {
        // Find element with the specific ID within the node
        $elements = $dom->xpathQuery('descendant::*[@id="' . $elementId . '"]', $node);

        if ($elements->length > 0) {
            $element = $elements->item(0);
            $existingStyle = $element->getAttribute('style');
            $hideStyle = 'display:none !important;';

            if (!empty($existingStyle)) {
                // If there's existing style, append display:none
                $element->setAttribute('style', $existingStyle . ' ' . $hideStyle);
            } else {
                // If no existing style, just add display:none
                $element->setAttribute('style', $hideStyle);
            }
        }
    }

    /**
     * Add display:block style to elements with OS7YA class after everything is extracted
     */
    protected function addDisplayBlockToOS7YA($dom, $node)
    {
        $overrideClass = 'OS7YA';

        // Find all elements with the override class within the node
        $os7yaElements = $dom->xpathQuery('descendant::*[contains(concat(" ", normalize-space(@class), " "), " ' . $overrideClass . ' ")]', $node);

        foreach ($os7yaElements as $element) {
            $existingStyle = $element->getAttribute('style');
            $displayBlockStyle = 'display:block !important;';

            if (!empty($existingStyle)) {
                // If there's existing style, append display:block
                $element->setAttribute('style', $existingStyle . ' ' . $displayBlockStyle);
            } else {
                // If no existing style, just add display:block
                $element->setAttribute('style', $displayBlockStyle);
            }
        }
    }

    /**
     * Trimmed, whitespace-collapsed text length of an element. Used to distinguish a
     * content-bearing wrapper from a bare control/icon during cleanup.
     */
    protected function meaningfulTextLength($element)
    {
        return mb_strlen(trim(preg_replace('/\s+/', ' ', $element->textContent)));
    }

    /**
     * Visible text length of an element, ignoring <style>/<script> bodies (a target holding
     * only a style block is still an empty placeholder).
     */
    protected function visibleTextLength($dom, $element)
    {
        $length = 0;
        foreach ($dom->xpathQuery('descendant::text()[not(ancestor::style) and not(ancestor::script)]', $element) as $text) {
            $length += self::textLength($text->nodeValue, false);
        }

        return $length;
    }

    /**
     * Length of the visible text, with all whitespace removed - including the non-breaking and
     * zero-width spaces trim() keeps, so an "&nbsp;"-only placeholder counts as empty.
     *
     * @param string $text
     * @param bool $isHtml strip <style>/<script>, tags and entities first
     * @return int
     */
    protected static function textLength($text, $isHtml = true)
    {
        if ($isHtml) {
            $text = html_entity_decode(
                strip_tags(preg_replace('~<(style|script)\b[\s\S]*?</\1\s*>~i', '', $text) ?? $text),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
        }
        $stripped = preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $text);
        if ($stripped === null) {
            // Not valid UTF-8: fall back to plain whitespace.
            $stripped = preg_replace('/\s+/', '', $text);
        }

        return mb_strlen($stripped, 'UTF-8');
    }

    /**
     * Remove non-content wrappers from the node.
     *
     * Carousels and visibility-control elements are never answer content and are removed outright.
     *
     * Buttons need more care: the June 2026 AIO layout builds the expanded answer as a nested
     * accordion of <button class="vDOt8c…"> elements that wrap ordinary block content
     * (div/ol/li/span). Deleting them strips the answer; but merely keeping the <button> tags
     * leaves the body trapped inside buttons, where a browser will not render the block content
     * as normal flow (so SGE_WIDGET_CONTENT looks complete to text extraction but renders blank).
     * So we UNWRAP content-bearing buttons — promote their children in place and drop the tag —
     * and delete only bare control buttons (Close / expand toggles / icons). Innermost-first so
     * the nested accordion flattens completely.
     *
     * Inline citation chips (<button data-icl-uuid> holding the source favicon, name and count,
     * e.g. "Panda London 2") are short by nature but part of the answer as Google shows it, so
     * they are unwrapped too. Brand detection strips their labels separately (QNca8b spans, see
     * SGEGenerateEventHelper::stripAioCitationChipLabels).
     */
    protected function removeElements($dom, $node)
    {
        foreach (['g-scrolling-carousel', 'omnient-visibility-control'] as $elementType) {
            $elements = $dom->xpathQuery('descendant::' . $elementType, $node);
            foreach ($elements as $element) {
                if ($element->parentNode) {
                    $element->parentNode->removeChild($element);
                }
            }
        }

        do {
            $buttons = $dom->xpathQuery('descendant::button[not(descendant::button)]', $node);
            $remaining = $buttons->length;
            foreach ($buttons as $button) {
                if (!$button->parentNode) {
                    continue;
                }
                // Content button or citation chip: lift its children out so they render as flow,
                // then drop the tag.
                if ($button->hasAttribute('data-icl-uuid')
                    || $this->meaningfulTextLength($button) >= self::MIN_CONTENT_TEXT_LENGTH) {
                    while ($button->firstChild) {
                        $button->parentNode->insertBefore($button->firstChild, $button);
                    }
                }
                $button->parentNode->removeChild($button);
            }
        } while ($remaining > 0);
    }

    /**
     * Convert inline math (≥30, ~271 …) to plain text.
     *
     * Google emits inline math ONLY as <svg><text> glyphs plus an opacity:0.001 MathML mirror —
     * both removed by the svg/animation cleanup — so the value would otherwise vanish ("(IMC ≥30)"
     * → "(IMC )"). The clean symbol lives in <img data-xpm-latex="\ge 30">: replace that leaf with a
     * text node, then drop the redundant (invisible) MathML mirror. Mirrors the display-path cleaner
     * SGEGenerateEventHelper::extractInlineMath so stored content and rendered content agree.
     */
    protected function extractInlineMath($dom, $node)
    {
        // Primary repair is string-level in cleanInlineMath() (before DOM parse). This is a DOM
        // fallback for any data-xpm-latex <img> that still slipped through (e.g. a math block whose
        // wrapper the string pass didn't match): replace that leaf with its symbol. We deliberately
        // do NOT removeChild() any <math>/<svg> here — in libxml those unclosed foreign tags nest
        // the rest of the answer inside them, so removing the node would delete whole sections.
        $imgs = [];
        foreach ($dom->xpathQuery('descendant::img[@data-xpm-latex]', $node) as $img) {
            $imgs[] = $img;
        }
        foreach ($imgs as $img) {
            if (!$img->parentNode) {
                continue;
            }
            $span = $img->ownerDocument->createElement('span');
            $span->appendChild($img->ownerDocument->createTextNode($this->latexToText($img->getAttribute('data-xpm-latex'))));
            $img->parentNode->replaceChild($span, $img);
        }
    }

    /**
     * Best-effort LaTeX → unicode for the small symbol set Google emits in AIO inline math.
     */
    protected function latexToText($latex)
    {
        return trim(strtr(trim((string)$latex), [
            '\\ge' => '≥', '\\le' => '≤', '\\sim' => '~', '\\approx' => '≈',
            '\\times' => '×', '\\pm' => '±', '\\,' => ' ',
        ]));
    }

    /**
     * Collapse Google's malformed inline-math blocks to a plain text symbol, on the raw payload
     * string (before DOM parsing). The block is <div data-xpm-copy-root …> … up to the first
     * "-->" (the trailing TgQPHd data comment); the <img data-xpm-latex> inside carries the clean
     * LaTeX. Replacing the whole block with the symbol removes the unclosed <math>/<svg>/<mo> tags
     * that otherwise make libxml swallow the rest of the answer.
     */
    /**
     * Strip Google jsl framework data-comments that survived decoding as LITERAL escaped text
     * (e.g. "\x3c!--TgQPHd|[]--&gt;" or "&lt;!--qkimaf …--&gt;") rather than real comment nodes.
     * These appear when a doubly-escaped mirror inside a TgQPHd block is decoded only once: the
     * opening "<" stays jsl-escaped ("\x3c" / "<" / "&lt;") and — crucially — the closing ">"
     * is HTML-entity-encoded ("&gt;"), so the block reads "\x3c!--…--&gt;" and libxml never sees a
     * real comment to drop. The payload is citation/request metadata, never answer content, and
     * otherwise renders verbatim in the AIO (ticket 869dg27m6). Real (decoded) comment nodes are
     * handled by the DOM comment strip in transformNode().
     */
    protected function stripLeakedComments($html)
    {
        if (strpos($html, '!--') === false) {
            return $html;
        }
        return preg_replace(
            '/(?:\\\\x3c|\\\\u003c|&lt;)!--[\s\S]*?--(?:>|&gt;|\\\\x3e|\\\\u003e)/i',
            '',
            $html
        );
    }

    protected function cleanInlineMath($html)
    {
        if (strpos($html, 'data-xpm-copy-root') === false) {
            return $html;
        }
        return preg_replace_callback(
            '/<div\b[^>]*\bdata-xpm-copy-root\b[^>]*>.*?-->/s',
            function ($m) {
                if (preg_match('/data-xpm-latex="([^"]*)"/', $m[0], $mm)) {
                    $sym = $this->latexToText(html_entity_decode($mm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    if ($sym !== '') {
                        return '<span class="aio-math">' . htmlspecialchars($sym, ENT_QUOTES) . '</span>';
                    }
                }
                return '';
            },
            $html
        );
    }

    /**
     * Unwrap answer nested inside <svg><path> icon shells; remove only text-less icon svgs.
     *
     * Google's malformed markup nests block answer content (div/ol/li/strong) inside 12px
     * <svg><path> link-icon shells. The old code KEPT those svgs wrapped — text extraction passed
     * but a browser will not lay out block HTML inside <svg>, so SGE_WIDGET_CONTENT rendered blank.
     * Unwrap any svg-namespace wrapper carrying real text (promote its children, drop the tag) and
     * remove only the text-less glyph icons. Loop until the glyph wrappers are fully flattened.
     * (svgs under the excluded classes — BMebGe/iPjmzb/nk9vdc/Sb7k4e — are left untouched as before.)
     */
    protected function removeSvgElements($dom, $node)
    {
        $exclusionClasses = ['BMebGe', 'iPjmzb', 'nk9vdc', 'Sb7k4e'];

        // Build the not(ancestor::...) clause dynamically from class list
        $exclusionParts = [];
        foreach ($exclusionClasses as $className) {
            $exclusionParts[] = 'ancestor::*[contains(concat(" ", normalize-space(@class), " "), " ' . $className . ' ")]';
        }
        $notExcluded = 'not(' . implode(' or ', $exclusionParts) . ')';

        $tags = ['svg', 'path', 'g', 'text', 'tspan', 'defs', 'symbol', 'use', 'mask', 'clippath', 'marker'];

        // 1) Flatten the svg-namespace glyph wrappers that carry answer text (innermost stabilises
        //    via the loop).
        do {
            $changed = false;
            foreach ($tags as $tag) {
                $els = [];
                foreach ($dom->xpathQuery('descendant::' . $tag . '[' . $notExcluded . ']', $node) as $el) {
                    $els[] = $el;
                }
                foreach ($els as $el) {
                    if (!$el->parentNode) {
                        continue;
                    }
                    if ($this->meaningfulTextLength($el) >= self::MIN_CONTENT_TEXT_LENGTH) {
                        while ($el->firstChild) {
                            $el->parentNode->insertBefore($el->firstChild, $el);
                        }
                        $el->parentNode->removeChild($el);
                        $changed = true;
                    }
                }
            }
        } while ($changed);

        // 2) Remove the now content-less glyph fragments (decorative icons + leftover svg bits).
        foreach ($tags as $tag) {
            $els = [];
            foreach ($dom->xpathQuery('descendant::' . $tag . '[' . $notExcluded . ']', $node) as $el) {
                $els[] = $el;
            }
            foreach ($els as $el) {
                if ($el->parentNode) {
                    $el->parentNode->removeChild($el);
                }
            }
        }
    }

    /**
     * Remove specific classes (dSKvsb and RDmXvc) from all elements
     */
    protected function removeSpecificClasses($dom, $node)
    {
        $classesToRemove = ['dSKvsb', 'RDmXvc', 'Hw7y8e', 'okxdqe'];

        foreach ($classesToRemove as $className) {
            // Find all elements with the specific class within the node
            $elements = $dom->xpathQuery('descendant::*[contains(concat(" ", normalize-space(@class), " "), " ' . $className . ' ")]', $node);

            foreach ($elements as $element) {
                $classAttr = $element->getAttribute('class');

                if (!empty($classAttr)) {
                    // Remove the specific class from the class attribute
                    $classes = explode(' ', $classAttr);
                    $filteredClasses = array_filter($classes, function($class) use ($className) {
                        return trim($class) !== $className;
                    });

                    $newClassAttr = implode(' ', $filteredClasses);
                    $newClassAttr = trim($newClassAttr);

                    if (empty($newClassAttr)) {
                        // Remove the class attribute entirely if no classes remain
                        $element->removeAttribute('class');
                    } else {
                        // Update the class attribute with the filtered classes
                        $element->setAttribute('class', $newClassAttr);
                    }
                }
            }
        }
    }

    /**
     * Process HTML content for injection - add required div and classes
     */
    protected function processHtmlForInjection($htmlContent)
    {
        try {
            // Create a temporary document to parse and modify the HTML
            $tempDoc = new \DOMDocument('1.0', 'UTF-8');
            @$tempDoc->loadHTML('<?xml encoding="UTF-8"><div>' . $htmlContent . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);

            $xpath = new \DOMXPath($tempDoc);

            // Add display:block style to elements with OS7YA class to override any display:none from CSS
            $os7yaElements = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " OS7YA ")]');
            foreach ($os7yaElements as $elem) {
                $existingStyle = $elem->getAttribute('style');
                $displayBlockStyle = 'display:block !important;';

                if (!empty($existingStyle)) {
                    // If there's existing style, append display:block
                    $elem->setAttribute('style', $existingStyle . ' ' . $displayBlockStyle);
                } else {
                    // If no existing style, just add display:block
                    $elem->setAttribute('style', $displayBlockStyle);
                }
            }

            // Find all ul elements
            $ulElements = $xpath->query('//ul');

            foreach ($ulElements as $ul) {
                // Add classes to ul elements
                $existingClass = $ul->getAttribute('class');
                $newClasses = 'zVKf0d Cgh8Qc';

                if (!empty($existingClass)) {
                    $ul->setAttribute('class', $existingClass . ' ' . $newClasses);
                } else {
                    $ul->setAttribute('class', $newClasses);
                }

                // Add div with suSUf class before the ul element
                $suSUfDiv = $tempDoc->createElement('div');
                $suSUfDiv->setAttribute('class', 'suSUf');

                // Insert the div before the ul element
                $ul->parentNode->insertBefore($suSUfDiv, $ul);
            }

            // Get the processed HTML (remove the wrapper div we added)
            $processedHtml = '';
            $wrapper = $tempDoc->documentElement;
            if ($wrapper) {
                foreach ($wrapper->childNodes as $child) {
                    $processedHtml .= $tempDoc->saveHTML($child);
                }
            }

            return $processedHtml ?: $htmlContent;

        } catch (\Exception $e) {
            // If DOM processing fails, return original content
            return $htmlContent;
        }
    }

    /**
     * Remove text fragment hash from URL to improve unique page identification
     * Removes #:~:text=... patterns from URLs
     */
    protected function cleanUrlHash($url)
    {
        // Remove text fragment identifiers (#:~:text=...)
        return preg_replace('/#:~:text=.*$/', '', $url);
    }

    /**
     * Convert bsmXxe div element to li element with K3KsMc class
     */
    protected function convertBsmXxeElementToLi($element)
    {
        try {
            // Check if this element has the bsmXxe class and is a div
            if ($element->nodeName === 'div' && $element->hasAttribute('class')) {
                $classes = explode(' ', $element->getAttribute('class'));
                if (in_array('bsmXxe', $classes)) {
                    // Create a new li element
                    $li = $element->ownerDocument->createElement('li');
                    $li->setAttribute('class', 'K3KsMc');

                    // Copy all child nodes from div to li
                    while ($element->firstChild) {
                        $li->appendChild($element->firstChild);
                    }

                    // Copy all attributes from div to li (except class which we're replacing)
                    if ($element->hasAttributes()) {
                        foreach ($element->attributes as $attr) {
                            if ($attr->nodeName !== 'class') {
                                $li->setAttribute($attr->nodeName, $attr->nodeValue);
                            }
                        }
                    }

                    // Replace the div with the li
                    $element->parentNode->replaceChild($li, $element);
                    return $li;
                }
            }

            return $element;
        } catch (\Exception $e) {
            // If conversion fails, return original element
            return $element;
        }
    }

}
