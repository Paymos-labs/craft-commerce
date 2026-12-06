<?php

declare(strict_types=1);

namespace Paymos\CraftCommerce;

use craft\commerce\services\Gateways;
use craft\events\RegisterComponentTypesEvent;
use Paymos\CraftCommerce\gateways\Gateway;
use yii\base\Event;

/**
 * Paymos Stablecoin Payment Gateway plugin for Craft Commerce 5.x.
 */
class Plugin extends \craft\base\Plugin
{
    public string $schemaVersion = '1.0.0';

    public function init(): void
    {
        parent::init();

        Event::on(
            Gateways::class,
            Gateways::EVENT_REGISTER_GATEWAY_TYPES,
            static function (RegisterComponentTypesEvent $event): void {
                $event->types[] = Gateway::class;
            }
        );
    }
}
