<?php

namespace App\Webhook;

/** Événements qu'un abonné peut recevoir. */
enum WebhookEventType: string
{
    /** La dernière humidité du sol reçue est passée sous la consigne de la serre. */
    case HumidityBelowSetpoint = 'humidity.below_setpoint';
    case IrrigationCommandCreated = 'irrigation.command.created';
    case IrrigationCommandStatusChanged = 'irrigation.command.status_changed';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }
}
