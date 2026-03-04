<?php

namespace esign\formierealsuite;

use craft\base\Event;
use craft\base\Plugin as BasePlugin;
use esign\formierealsuite\integrations\crm\Realsuite;
use verbb\formie\events\RegisterIntegrationsEvent;
use verbb\formie\services\Integrations;

/**
 * Formie Realsuite Integration plugin
 *
 * @method static Plugin getInstance()
 * @author Esign <support.web@dynamate.be>
 * @copyright Esign
 * @license MIT
 */
class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.0.0';

    public function init(): void
    {
        parent::init();

        $this->attachEventHandlers();
    }

    private function attachEventHandlers(): void
    {
        Event::on(
            Integrations::class,
            Integrations::EVENT_REGISTER_INTEGRATIONS,
            function(RegisterIntegrationsEvent $event) {
                $event->crm[] = Realsuite::class;
            }
        );
    }
}
