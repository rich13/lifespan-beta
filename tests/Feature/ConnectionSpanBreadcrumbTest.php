<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class ConnectionSpanBreadcrumbTest extends TestCase
{
    public function test_connection_page_breadcrumb_ends_with_the_object_name(): void
    {
        [$user, $subject, $object, $connectionSpan] = $this->educationConnection();

        $response = $this->actingAs($user)->get($this->connectionUrl($connectionSpan));

        $response->assertOk();
        $response->assertSee(route('spans.show', $subject), false);
        $response->assertSee('studied at');
        $this->assertMatchesRegularExpression(
            '/<a href="' . preg_quote(route('spans.show', $object), '/') . '"[^>]*>\s*' . preg_quote($object->getDisplayTitle(), '/') . '\s*<\/a>/',
            $response->getContent()
        );
        $this->assertDoesNotMatchRegularExpression(
            '/breadcrumb-item active[^>]*>\s*' . preg_quote($object->getDisplayTitle(), '/') . '\s*</',
            $response->getContent()
        );
        $this->assertDoesNotMatchRegularExpression(
            '/breadcrumb-item[^>]*>\s*' . preg_quote($connectionSpan->getDisplayTitleWithDates(), '/') . '\s*</',
            $response->getContent()
        );
        $response->assertSee('data-span-status-bar', false);
        $response->assertSee($connectionSpan->getDisplayDateRange());
    }

    public function test_regular_span_page_breadcrumb_shows_the_name_without_dates(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1960,
            'end_year' => null,
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $response = $this->actingAs($user)->get(route('spans.show', $span));

        $response->assertOk();
        $this->assertMatchesRegularExpression(
            '/breadcrumb-item active[^>]*>\s*' . preg_quote($span->fresh()->getDisplayTitle(), '/') . '\s*</',
            $response->getContent()
        );
        $this->assertDoesNotMatchRegularExpression(
            '/breadcrumb-item active[^>]*>\s*' . preg_quote($span->fresh()->getDisplayTitleWithDates(), '/') . '\s*</',
            $response->getContent()
        );
        $response->assertSee('data-span-status-dates', false);
        $response->assertSee($span->fresh()->getDisplayDateRange());
    }

    /**
     * @return array{0: User, 1: Span, 2: Span, 3: Span}
     */
    private function educationConnection(): array
    {
        $type = ConnectionType::query()->where('type', 'education')->first();
        $this->assertNotNull($type, 'The education connection type is missing from the test database.');

        $user = User::factory()->create();
        $subject = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1960,
            'end_year' => null,
            'metadata' => ['subtype' => 'public_figure'],
        ]);
        $object = Span::factory()->create([
            'name' => 'Alleyns',
            'type_id' => 'organisation',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1619,
            'end_year' => null,
        ]);
        $connectionSpan = Span::factory()->create([
            'name' => 'Robert Holden studied at Alleyns',
            'type_id' => 'connection',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1971,
            'end_year' => 1978,
            'start_precision' => 'year',
            'end_precision' => 'year',
        ]);

        Connection::create([
            'parent_id' => $subject->id,
            'child_id' => $object->id,
            'type_id' => 'education',
            'connection_span_id' => $connectionSpan->id,
        ]);

        return [$user, $subject, $object->fresh(), $connectionSpan->fresh()];
    }

    private function connectionUrl(Span $connectionSpan): string
    {
        $connection = Connection::query()
            ->where('connection_span_id', $connectionSpan->id)
            ->with(['parent', 'child', 'type'])
            ->firstOrFail();

        return route('spans.connection.by-id', [
            'subject' => $connection->parent,
            'predicate' => str_replace(' ', '-', $connection->type->forward_predicate),
            'object' => $connection->child,
            'shortId' => $connectionSpan->short_id,
        ]);
    }
}
