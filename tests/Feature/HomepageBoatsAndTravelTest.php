<?php

namespace Tests\Feature;

use App\Support\Services;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Follow-ups plan, item 9: Boats and Travel each get a "What we do" card
 * on the homepage — absent while off, tagged while coming soon, plain when
 * on. Asserted on each card's own sentence, because the nav may link the
 * same pages.
 */
class HomepageBoatsAndTravelTest extends TestCase
{
    use RefreshDatabase;

    private const BOATS = 'Speedboats and ferries between the islands, and cargo or charters on request.';

    private const TRAVEL = 'Flights, hotels and visas for trips abroad, planned for you.';

    /** The "What we do" section, so a tag elsewhere on the page cannot pass for the card's. */
    private function whatWeDo(): string
    {
        $html = (string) $this->get('/en')->assertOk()->getContent();
        $start = strpos($html, 'What we do');
        $this->assertNotFalse($start);

        return substr($html, $start, (int) strpos($html, '</section>', $start) - $start);
    }

    public function test_no_card_while_the_service_is_off(): void
    {
        Services::save(['transport' => Services::OFF, 'travel' => Services::OFF]);

        $section = $this->whatWeDo();
        $this->assertStringNotContainsString(self::BOATS, $section);
        $this->assertStringNotContainsString(self::TRAVEL, $section);
    }

    public function test_coming_soon_shows_the_card_with_the_tag(): void
    {
        Services::save(['transport' => Services::COMING_SOON, 'travel' => Services::OFF]);

        $section = $this->whatWeDo();
        $this->assertStringContainsString(self::BOATS, $section);
        $this->assertStringContainsString('href="'.route('transport.index').'"', $section);
        $this->assertStringContainsString('Coming soon', $section);
        $this->assertStringNotContainsString(self::TRAVEL, $section);
    }

    public function test_on_shows_the_card_without_the_tag(): void
    {
        Services::save(['transport' => Services::ON, 'travel' => Services::ON]);

        $section = $this->whatWeDo();
        $this->assertStringContainsString(self::BOATS, $section);
        $this->assertStringContainsString(self::TRAVEL, $section);
        $this->assertStringContainsString('href="'.route('travel.index').'"', $section);
        $this->assertStringNotContainsString('Coming soon', $section);
    }
}
