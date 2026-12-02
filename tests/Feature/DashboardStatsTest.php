<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionVrchatStay;
use App\Models\ShareLink;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsHighlightWords;
use Tests\TestCase;

class DashboardStatsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsHighlightWords;

    private function icsFixture(): string
    {
        $today = now('UTC')->format('Ymd');

        return <<<ICS
        BEGIN:VCALENDAR
        VERSION:2.0
        PRODID:-//WhenTheFox Test Fixtures//EN
        BEGIN:VEVENT
        UID:work-1@example.com
        DTSTAMP:{$today}T000000Z
        DTSTART:{$today}T090000Z
        DTEND:{$today}T110000Z
        SUMMARY:Work block
        END:VEVENT
        BEGIN:VEVENT
        UID:alice-1@example.com
        DTSTAMP:{$today}T000000Z
        DTSTART:{$today}T140000Z
        DTEND:{$today}T150000Z
        SUMMARY:Coffee with Alice
        END:VEVENT
        END:VCALENDAR
        ICS;
    }

    private function mockCalendarResponse(string $icsBody): void
    {
        $mock = new MockHandler([new Response(200, [], $icsBody)]);
        $this->app->bind(Client::class, fn () => new Client(['handler' => HandlerStack::create($mock)]));
    }

    public function test_returns_no_calendar_error_when_the_owner_has_no_calendar_url(): void
    {
        $user = User::factory()->create(['calendar_url_ciphertext' => null]);

        $response = $this->actingAs($user)->getJson('/dashboard/stats/availability');

        $response->assertOk();
        $response->assertJsonPath('error', 'no_calendar');
    }

    /**
     * timezone defaults to null now (no DB default, no app-level fallback
     * at creation — see User's own doc history) until an owner's first
     * Settings save; this endpoint's own "today"/"this week" boundaries
     * still need to work before that ever happens, via
     * DashboardController's `$user->timezone ?? 'UTC'`.
     */
    public function test_stats_endpoint_works_for_a_user_who_has_never_set_a_timezone(): void
    {
        $user = User::factory()->create(['calendar_url_ciphertext' => null]);

        $this->assertNull($user->timezone);

        $response = $this->actingAs($user)->getJson('/dashboard/stats/availability');

        $response->assertOk();
        $response->assertJsonPath('error', 'no_calendar');
    }

    public function test_an_unauthenticated_visitor_cannot_use_the_stats_endpoint(): void
    {
        $response = $this->getJson('/dashboard/stats/availability');

        $response->assertStatus(401);
    }

    public function test_breakdown_rows_are_returned_for_a_configured_calendar(): void
    {
        $this->mockCalendarResponse($this->icsFixture());

        $user = User::factory()->create([
            'calendar_url_ciphertext' => Crypt::encryptString('https://example.com/secret.ics'),
            'timezone' => 'UTC',
            'calendar_parsing_mode' => 'full_detail',
        ]);

        $response = $this->actingAs($user)->getJson('/dashboard/stats/availability');

        $response->assertOk();
        $rows = $response->json('rows');
        $this->assertSame(['Today', 'This week', 'Past 30 days', 'Past 90 days'], array_column($rows, 'title'));

        $today = $rows[0];
        $this->assertFalse($today['notAvail']);
    }

    public function test_the_agenda_returns_the_owners_blocks_with_highlights_and_theme(): void
    {
        [$user] = $this->ownerWithAliceLink();

        $response = $this->actingAs($user)->getJson('/dashboard/agenda')->assertOk();

        $types = array_column($response->json('events'), 'type');
        $this->assertContains('unavailable', $types);
        $this->assertContains('highlighted', $types);
        $response->assertJsonStructure(['timezone', 'colors' => ['free', 'now'], 'icons' => ['free']]);
    }

    public function test_the_agenda_needs_a_calendar_and_a_login(): void
    {
        $this->getJson('/dashboard/agenda')->assertStatus(401);

        $user = User::factory()->create(['calendar_url_ciphertext' => null]);
        $this->actingAs($user)->getJson('/dashboard/agenda')->assertJsonPath('error', 'no_calendar');
    }

    /** @return array{0: User, 1: Connection, 2: ShareLink} */
    private function ownerWithAliceLink(): array
    {
        // One calendar fetch per stats request, and a test makes up to two.
        $mock = new MockHandler([new Response(200, [], $this->icsFixture()), new Response(200, [], $this->icsFixture())]);
        $this->app->bind(Client::class, fn () => new Client(['handler' => HandlerStack::create($mock)]));

        $user = User::factory()->create([
            'calendar_url_ciphertext' => Crypt::encryptString('https://example.com/secret.ics'),
            'timezone' => 'UTC',
            'calendar_parsing_mode' => 'full_detail',
        ]);
        $connection = Connection::create(['id' => Str::uuid(), 'user_id' => $user->id, 'name_ciphertext' => 'opaque']);
        $shareLink = ShareLink::factory()->for($user)->create(['connection_id' => $connection->id]);
        $this->seedHighlightWords($user, $shareLink, ['Alice']);

        return [$user, $connection, $shareLink];
    }

    private function vrStay(Connection $connection, string $start, string $end): void
    {
        ConnectionVrchatStay::create([
            'connection_id' => $connection->id,
            'vrchat_user_id_hash' => 'hash',
            'dedupe_hash' => 'dedupe-'.$start,
            'payload' => ['vrchat_user_id' => 'usr_x', 'start' => $start, 'end' => $end, 'duration_ms' => 0, 'other_player_count' => 0],
        ]);
    }

    public function test_calendar_time_and_vrchat_time_that_overlap_are_counted_once(): void
    {
        [$user, $connection] = $this->ownerWithAliceLink();
        $today = now('UTC')->format('Y-m-d');

        // "Coffee with Alice" is 14:00-15:00; the stay runs 14:30-15:30, so together they cover 90 minutes, not 120.
        $this->vrStay($connection, "{$today}T14:30:00Z", "{$today}T15:30:00Z");

        $highlights = $this->actingAs($user)->getJson('/dashboard/stats/availability')->assertOk()->json('highlights');

        $this->assertCount(1, $highlights);
        $this->assertSame(90, $highlights[0]['minutes']);
    }

    public function test_a_vrchat_stay_inside_the_calendar_event_adds_nothing_and_one_outside_adds_its_length(): void
    {
        [$user, $connection] = $this->ownerWithAliceLink();
        $today = now('UTC')->format('Y-m-d');

        $this->vrStay($connection, "{$today}T14:10:00Z", "{$today}T14:50:00Z");
        $highlights = $this->actingAs($user)->getJson('/dashboard/stats/availability')->json('highlights');
        $this->assertSame(60, $highlights[0]['minutes']);

        $this->vrStay($connection, "{$today}T18:00:00Z", "{$today}T18:45:00Z");
        $highlights = $this->actingAs($user)->getJson('/dashboard/stats/availability')->json('highlights');
        $this->assertSame(105, $highlights[0]['minutes']);
    }

    public function test_a_share_link_with_words_appears_in_the_highlights_leaderboard_labeled_by_its_linked_connection(): void
    {
        $this->mockCalendarResponse($this->icsFixture());

        $user = User::factory()->create([
            'calendar_url_ciphertext' => Crypt::encryptString('https://example.com/secret.ics'),
            'timezone' => 'UTC',
            'calendar_parsing_mode' => 'full_detail',
        ]);

        $connection = Connection::create([
            'id' => Str::uuid(),
            'user_id' => $user->id,
            'name_ciphertext' => 'opaque-ciphertext-blob',
        ]);
        $shareLink = ShareLink::factory()->for($user)->create(['connection_id' => $connection->id]);
        $this->seedHighlightWords($user, $shareLink, ['Alice']);

        $response = $this->actingAs($user)->getJson('/dashboard/stats/availability');

        $response->assertOk();
        $highlights = $response->json('highlights');
        $this->assertCount(1, $highlights);
        $this->assertSame($shareLink->id, $highlights[0]['share_link_id']);
        $this->assertSame((string) $connection->id, $highlights[0]['connection']['id']);
        $this->assertSame('opaque-ciphertext-blob', $highlights[0]['connection']['name_ciphertext']);
        $this->assertGreaterThan(0, $highlights[0]['minutes']);

        // Never a plaintext label — only ciphertext/ids cross the wire.
        $this->assertArrayNotHasKey('label', $highlights[0]);
    }

    public function test_a_share_link_with_no_words_is_excluded_from_the_leaderboard(): void
    {
        $this->mockCalendarResponse($this->icsFixture());

        $user = User::factory()->create([
            'calendar_url_ciphertext' => Crypt::encryptString('https://example.com/secret.ics'),
            'timezone' => 'UTC',
            'calendar_parsing_mode' => 'full_detail',
        ]);

        ShareLink::factory()->for($user)->create();

        $response = $this->actingAs($user)->getJson('/dashboard/stats/availability');

        $response->assertOk();
        $this->assertCount(0, $response->json('highlights'));
    }

    public function test_a_share_link_with_words_but_no_matched_minutes_appears_in_the_no_time_list(): void
    {
        $this->mockCalendarResponse($this->icsFixture());

        $user = User::factory()->create([
            'calendar_url_ciphertext' => Crypt::encryptString('https://example.com/secret.ics'),
            'timezone' => 'UTC',
            'calendar_parsing_mode' => 'full_detail',
        ]);

        $shareLink = ShareLink::factory()->for($user)->create();
        $this->seedHighlightWords($user, $shareLink, ['Bob']);

        $response = $this->actingAs($user)->getJson('/dashboard/stats/availability');

        $response->assertOk();
        $this->assertCount(0, $response->json('highlights'));
        $noTime = $response->json('highlightsNoTime');
        $this->assertCount(1, $noTime);
        $this->assertSame($shareLink->id, $noTime[0]['share_link_id']);
    }

    public function test_an_archived_share_link_with_words_but_no_matched_minutes_is_excluded_from_the_no_time_list(): void
    {
        $this->mockCalendarResponse($this->icsFixture());

        $user = User::factory()->create([
            'calendar_url_ciphertext' => Crypt::encryptString('https://example.com/secret.ics'),
            'timezone' => 'UTC',
            'calendar_parsing_mode' => 'full_detail',
        ]);

        $shareLink = ShareLink::factory()->for($user)->archived()->create();
        $this->seedHighlightWords($user, $shareLink, ['Bob']);

        $response = $this->actingAs($user)->getJson('/dashboard/stats/availability');

        $response->assertOk();
        $this->assertCount(0, $response->json('highlights'));
        $this->assertCount(0, $response->json('highlightsNoTime'));
    }
}
