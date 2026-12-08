<?php

declare(strict_types=1);

/**
 * Push copy, rendered per device language (PlatformNotification::fcmFor).
 * The in-app and SMS copies stay English and are built at the call site.
 */
return [

    'boda' => [
        'offline' => [
            'title' => 'We took you offline',
            'missed_offers' => "You missed :count trip requests in a row. Go online again when you're ready.",
            'commission_unpaid' => 'Pay your unpaid fee of KSh :amount to go online again.',
        ],
        'withdrawn' => [
            'title' => 'Ride offer withdrawn',
            'body' => 'This ride offer is no longer available.',
        ],
        'offer' => [
            'title' => 'KSh :fare · :pickup · :pickup_distance m',
            'title_no_address' => 'KSh :fare · :pickup_distance m to pickup',
            'body' => 'To :dropoff · :distance km',
            'body_no_address' => 'Trip distance: :distance km',
        ],
        'cancelled' => [
            'title' => 'Ride cancelled',
            'passenger' => 'The passenger cancelled the ride.',
            'system' => 'The ride was cancelled.',
        ],
        'closed_by_support' => [
            'title' => 'Ride closed by support',
            'body' => 'Your ride was marked complete and its commission recorded.',
        ],
        'passenger' => [
            'ride_accepted' => [
                'title' => 'Rider on the way: :plate',
                'body' => ':name on :plate is coming to pick you up.',
                'body_no_name' => 'Your rider on :plate is coming to pick you up.',
            ],
            'rider_arrived' => [
                'title' => 'Your rider has arrived: :plate',
                'body' => 'Your rider is waiting at the pickup point.',
            ],
            'ride_started' => [
                'title' => 'Your trip has started',
                'body' => 'You are on your way. The fare is KES :fare.',
            ],
            'ride_completed' => [
                'title' => 'Ride complete',
                'body' => 'You have arrived. Pay the rider KES :fare.',
                'body_support' => 'Your ride has been marked complete.',
            ],
            'rider_handed_back' => [
                'title' => 'Finding you another rider (:plate cancelled)',
                'body' => 'Your rider cancelled. We are finding you another one.',
            ],
            'ride_no_rider' => [
                'title' => 'No rider found',
                'body' => 'We could not find a rider for your trip. Please try again.',
            ],
        ],
        'safety' => [
            'share' => ':name is sharing a :brand boda trip with you. Follow it live: :url',
            'sos' => 'SOS from :name on a :brand boda trip. See where they are: :url',
            'someone' => 'Your contact',
        ],
    ],

    'owner_statement' => [
        'title' => ':day: KES :net left',
        'body' => ':buses buses · :trips trips · KES :collected collected, KES :expenses expenses',
    ],

    'vehicle_alert' => [
        'offline' => [
            'title' => ':plate went offline',
            'body' => 'No location since :time, during its shift.',
        ],
        'noon' => [
            'title' => ':plate: no collections by noon',
            'body' => 'On shift since :since with no payment yet.',
        ],
    ],

    'lost_item' => [
        'crew' => [
            'title' => 'Lost item on :plate',
            'body' => ':category: :description (:when)',
        ],
        'found' => [
            'title' => 'Your :category was found',
            'body' => 'It is at :place. Show reference :reference to collect it.',
        ],
        'not_found' => [
            'title' => 'Your :category was not on :plate',
            'body' => 'The crew checked the matatu and did not find it.',
        ],
    ],

    // Lowercase: these read inside a sentence ("Your phone was found").
    'category' => [
        'phone' => 'phone',
        'wallet' => 'wallet',
        'bag' => 'bag',
        'keys' => 'keys',
        'id_document' => 'ID or document',
        'clothing' => 'clothing',
        'umbrella' => 'umbrella',
        'other' => 'item',
    ],

    'when' => [
        'today' => 'today',
        'on' => 'on :date',
    ],

    // An M-Pesa QR fare settled after the passenger left the prompt
    // (PaymentUpdates::push). The failed body carries the reason sentence
    // from PaymentStatus, which is English.
    'qr_fare' => [
        'paid' => [
            'title' => 'Fare paid',
            'body' => 'Paid KES :amount to :plate · :receipt',
        ],
        'paid_no_receipt' => [
            'title' => 'Fare paid',
            'body' => 'Paid KES :amount to :plate',
        ],
        'failed' => [
            'title' => 'Payment failed',
            'body' => 'KES :amount to :plate was not paid. :reason',
        ],
    ],
];
