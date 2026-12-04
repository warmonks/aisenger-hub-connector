<?php

namespace Aisenger\HubConnector\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Aisenger\HubConnector\Events\SendsHubEvents;
use Aisenger\HubConnector\Signature;
use Aisenger\HubConnector\Support\Hub;

class Saree extends Model
{
    use SendsHubEvents;

    protected $guarded = [];

    public function toHubEvents(string $action): array
    {
        if ($action === 'deleted') {
            return [['product.deleted', ['id' => (string) $this->id]]];
        }
        $events = [['product.updated', ['id' => (string) $this->id, 'title' => $this->title]]];
        if ($this->wasChanged('stock')) {
            $events[] = ['stock.changed', ['productId' => (string) $this->id, 'quantity' => $this->stock]];
        }

        return $events;
    }
}

class EventsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('sarees', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->integer('stock');
            $t->timestamps();
        });
        Http::fake(['hub.example.com/*' => Http::response(['accepted' => 1, 'duplicates' => 0], 202)]);
    }

    public function test_model_changes_are_sent_to_the_hub_signed(): void
    {
        $saree = Saree::create(['title' => 'Red silk', 'stock' => 3]);
        $saree->update(['stock' => 0]);
        $saree->delete();

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]);
        $this->assertCount(3, $sent);
        $types = $sent->map(fn (Request $r) => array_column($r->data()['events'], 'type'))->all();
        $this->assertSame([['product.updated'], ['product.updated', 'stock.changed'], ['product.deleted']], $types);

        /** @var Request $first */
        $first = $sent->first();
        $this->assertSame('https://hub.example.com/connectors/v1/events', $first->url());
        $this->assertSame(self::KEY, $first->header(Signature::KEY_HEADER)[0]);
        $this->assertNull(Signature::check(
            self::SECRET,
            'POST',
            '/connectors/v1/events',
            $first->body(),
            $first->header(Signature::TIMESTAMP_HEADER)[0],
            $first->header(Signature::SIGNATURE_HEADER)[0],
        ));
    }

    public function test_events_can_be_sent_by_hand_with_a_stable_id(): void
    {
        Hub::event('shipment.updated', 'LC-1042', ['orderId' => 'LC-1042', 'trackingNumber' => 'DL123']);
        Http::assertSent(function (Request $r) {
            $event = $r->data()['events'][0];

            return $event['type'] === 'shipment.updated'
                && strlen($event['id']) === 40
                && $event['data']['trackingNumber'] === 'DL123';
        });
    }

    public function test_nothing_is_sent_until_configured(): void
    {
        config(['hub.key' => null]);
        Saree::create(['title' => 'Blue', 'stock' => 1]);
        Http::assertNothingSent();
    }

    public function test_hub_outages_throw_so_the_queue_retries(): void
    {
        // A second host: the fake from setUp keeps answering hub.example.com.
        config(['hub.url' => 'https://down.example.com']);
        Http::fake(['down.example.com/*' => Http::response('down', 503)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The Hub answered 503');
        Saree::create(['title' => 'Green', 'stock' => 2]);
    }

    public function test_money_and_phone_helpers(): void
    {
        $this->assertSame(['amount' => 129950, 'currency' => 'INR'], Hub::money('1299.50'));
        $this->assertSame(['amount' => 1500, 'currency' => 'AED'], Hub::money(15, 'aed'));
        $this->assertSame('+919876543210', Hub::phone('98765 43210'));
        $this->assertSame('+971501234567', Hub::phone('+971 50 123 4567'));
        $this->assertSame('+971501234567', Hub::phone('00971501234567'));
        $this->assertNull(Hub::phone(''));
    }
}
