<?php
/**
 * @license see LICENSE
 */

namespace Serps\Test\TDD\SearchEngine\Google\Parser;

use Serps\SearchEngine\Google\GoogleUrl;
use Serps\SearchEngine\Google\NaturalResultType;
use Serps\SearchEngine\Google\Page\GoogleDom;
use Serps\SearchEngine\Google\Parser\Evaluated\Rule\Natural\SGEWidget;

/**
 * AIO source chips whose link is an encrypted /goto (869ffxgvc, Dec 2026).
 *
 * @covers Serps\SearchEngine\Google\Parser\Evaluated\Rule\Natural\SGEWidget
 */
class AimcGotoChipTest extends \PHPUnit_Framework_TestCase
{
    const UUID = '8da5f7fd-84e6-4d14-b3f7-b5280675ec9a';

    private function favicon($origin)
    {
        return 'https://encrypted-tbn0.gstatic.com/faviconV2?url=' . $origin . '&client=AIM&size=32';
    }

    private function comment(array $tuple, $prefix = 'TgQPHd|||kB0Yic|')
    {
        return '<!--' . $prefix . htmlspecialchars(json_encode([$tuple])) . '-->';
    }

    private function chip($origin, $link, $uuid = self::UUID, $prefix = 'TgQPHd|||kB0Yic|')
    {
        return $this->comment([$uuid, null, null, 0, $this->favicon($origin), 'Example', 2, $link], $prefix);
    }

    private function card($origin, $link, $title = 'A "quoted" title', $uuid = self::UUID)
    {
        return $this->comment([$uuid, [$title, 'snippet', $this->favicon($origin), $origin, null, $link]]);
    }

    /** jsl.dh() script that fills element $id with $html, escaped the way Google does. */
    private function payload($id, $html)
    {
        $js = str_replace(['\\', "'", '<', '>', '=', '&'], ['\\\\', "\\'", '\x3c', '\x3e', '\x3d', '\x26'], $html);

        return "<script>(function(){[{id:'" . $id . "'},function(){window.jsl.dh(this.id,'" . $js . "');}]})();</script>";
    }

    /** Runs the whole widget extraction, so the empty-only guard and the reader order are covered. */
    private function parse($aimc, $outside = '')
    {
        $answer = str_repeat('Answer text of the overview. ', 20);
        $html = '<html><body><div id="rso"><div id="eKIzJc" jsname="ZLxsqf"><div id="folsrch-1"><div data-subtree="aimc"><p>'
            . $answer . '</p>' . $aimc . '</div></div></div></div>' . $outside . '</body></html>';
        $dom = new GoogleDom($html, GoogleUrl::fromString('https://www.google.com/search?q=test'));
        $node = $dom->getXpath()->query('//*[@id="eKIzJc"]')->item(0);
        $extract = (new \ReflectionClass(SGEWidget::class))->getMethod('extractWidgetData');
        $extract->setAccessible(true);
        $data = $extract->invoke(new SGEWidget(), $dom, $node, SGEWidget::MODE_HARDCODED, true);
        $this->assertTrue($data[NaturalResultType::SGE_WIDGET_LOADED]);

        return $data;
    }

    private function links($aimc, $outside = '')
    {
        $data = $this->parse($aimc, $outside);

        return $data[NaturalResultType::SGE_WIDGET_LINKS];
    }

    public function testGotoChipIsCitedByItsFaviconOrigin()
    {
        foreach (['TgQPHd|||', 'TgQPHd|||kB0Yic|'] as $prefix) {
            $data = $this->parse($this->chip('https://www.example.org', '/goto?url=CAES1', self::UUID, $prefix));
            $links = $data[NaturalResultType::SGE_WIDGET_LINKS];

            $this->assertSame(['https://www.example.org'], array_column($links, 'url'));
            $this->assertSame([true], array_column($links, 'domain_only'));
            $this->assertSame(1, $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['aimc_goto_chip_fallback_links']);
            $this->assertSame(1, $data[NaturalResultType::SGE_WIDGET_DIAGNOSTICS]['goto_citation_links_recovered']);
        }
    }

    public function testCardsInThePayloadReplaceTheirChipAndCarryTheHeadline()
    {
        $links = $this->links(
            $this->chip('https://a.example', '/goto?url=CAES1') . '<div id="sdh_1"></div>',
            $this->payload('sdh_1', '<div>' . $this->card('https://a.example', '/goto?url=CAES2')
                . $this->card('https://b.example', '/goto?url=CAES3', "B's page") . '</div>')
        );

        $this->assertSame(['https://a.example', 'https://b.example'], array_column($links, 'url'));
        $this->assertSame(['A "quoted" title', "B's page"], array_column($links, 'headline'));
        $this->assertSame(['a.example', 'b.example'], array_column($links, 'title'));
    }

    public function testChipWithoutASiteOfItsOwnYieldsItsCards()
    {
        $links = $this->links($this->comment([self::UUID, null, null, 0, '', '', 2, '']) . $this->card('https://a.example', '/goto?url=CAES1'));

        $this->assertSame(['https://a.example'], array_column($links, 'url'));
    }

    public function testChipsKeepPageOrderAndRepeatedOriginsCountOnce()
    {
        $links = $this->links(
            '<div id="sdh_1"></div>' . $this->chip('https://a.example', '/goto?url=CAES2', 'uuid-2') . $this->chip('https://b.example', '/goto?url=CAES3', 'uuid-3'),
            $this->payload('sdh_1', $this->chip('https://b.example', '/goto?url=CAES1', 'uuid-1'))
        );

        $this->assertSame(['https://b.example', 'https://a.example'], array_column($links, 'url'));
    }

    public function testARealUrlChipStillWins()
    {
        $links = $this->links($this->chip('https://a.example', '/goto?url=CAES1', 'uuid-1') . $this->chip('https://b.example', 'https://b.example/page', 'uuid-2'));

        $this->assertSame(['https://b.example/page'], array_column($links, 'url'));
        $this->assertSame([false], array_column($links, 'domain_only'));
    }

    public function testSourcesOutsideThePagesAioAreNotCited()
    {
        $chip = $this->chip('https://paa.example', '/goto?url=CAES1');

        $this->assertSame([], $this->links(
            $this->card('https://other-chip.example', '/goto?url=CAES2', 'Card without its chip', 'uuid-9'),
            '<div class="related-question-pair"><div jsname="ZLxsqf"><div data-subtree="aimc">' . $chip . '</div></div></div>'
            . '<div id="elsewhere"></div>' . $this->payload('elsewhere', $chip)
        ));
    }

    public function testChipsWithoutAUsableOriginAreSkipped()
    {
        $this->assertSame([], $this->links(
            $this->chip('', '/goto?url=CAES1', 'uuid-1') . $this->chip('https://www.google.com', '/goto?url=CAES2', 'uuid-2')
            . '<!--TgQPHd|||kB0Yic|[[&quot;/goto?url=CAES4&quot;,null,[1]]]--><!--TgQPHd||||[]-->'
        ));
    }
}
