<?php

namespace Aisenger\HubConnector\Events;

use Illuminate\Database\Eloquent\Model;
use Aisenger\HubConnector\Support\Hub;

/**
 * For your Product and Order models: tells the Hub when one is saved or deleted. Implement
 * toHubEvents() to say which events a change means, e.g. for a product:
 *
 *   public function toHubEvents(string $action): array
 *   {
 *       if ($action === 'deleted') return [['product.deleted', ['id' => (string) $this->id]]];
 *       $events = [['product.updated', app(HubCommerce::class)->getProduct((string) $this->id)]];
 *       if ($this->wasChanged('stock')) $events[] = ['stock.changed', [...]];
 *       return $events;
 *   }
 *
 * Event types: product.updated, product.deleted, stock.changed, order.created,
 * order.status_changed, shipment.updated (and checkout.started by hand, Hub::checkoutStarted).
 *
 * @mixin Model
 */
trait SendsHubEvents
{
    /**
     * @return list<array{0: string, 1: array<string, mixed>}> [type, data] pairs
     */
    abstract public function toHubEvents(string $action): array;

    public static function bootSendsHubEvents(): void
    {
        static::created(fn (Model $model) => self::sendHubEvents($model, 'created'));
        static::updated(fn (Model $model) => self::sendHubEvents($model, 'updated'));
        static::deleted(fn (Model $model) => self::sendHubEvents($model, 'deleted'));
    }

    private static function sendHubEvents(Model $model, string $action): void
    {
        /** @var self&Model $model */
        $events = [];
        foreach ($model->toHubEvents($action) as [$type, $data]) {
            $events[] = Hub::eventPayload($type, (string) $model->getKey(), $data);
        }
        SendHubEvents::dispatchEvents($events);
    }
}
