<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The notification categories the mobile app renders (icon + deep-link). The
 * backing string is what the app switch-maps on, lowercased.
 *
 * Only values with a real trigger are defined — the C# system carried six but
 * ever emitted only one, leaving five aspirational placeholders. Add a case here
 * when, and only when, something actually dispatches it.
 *
 * Deep-link note (from the app): only `Trip` with a non-empty referenceId
 * deep-links (to the passenger ticket); every other type opens the list. So a
 * notification meant to open the booking uses Trip + referenceId = booking id.
 */
enum NotificationType: string
{
    case Trip = 'trip';
    case Payment = 'payment';
    case Assignment = 'assignment';
    case Promo = 'promo';
    case System = 'system';

    // Opens the crew inbox or the passenger's own report, depending on who is
    // signed in; the app decides from the session, not from the type.
    case LostItem = 'lost_item';

    // referenceId is the statement DATE (2026-10-21), not an id.
    case OwnerStatement = 'owner_statement';

    case VehicleAlert = 'vehicle_alert';

    // NO LONGER SENT. A followed school bus nearing the parent's stop (the
    // follow feature was replaced by saved buses, whose arrival alert the
    // app works out itself; docs/school-bus-tracking.md). Kept so the
    // notification rows already stored with this type still read back.
    case BusApproaching = 'bus_approaching';

    // Boda ride-hailing; referenceId is the boda ride id.
    case Ride = 'ride';

    // A boda rider application changed; referenceId is the application uuid.
    case BodaApplicationUpdated = 'boda_application_updated';
}
