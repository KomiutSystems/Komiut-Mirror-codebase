<?php

declare(strict_types=1);

/**
 * Swahili push copy. Wording follows the app's own `lib/l10n/app_sw.arb` so a
 * push and the screen it opens use the same words — "haionekani tena" for a bus
 * that stopped reporting, "Kimepatikana" for a found item.
 */
return [

    'boda' => [
        'offline' => [
            'title' => 'Tumekuondoa mtandaoni',
            'missed_offers' => 'Umekosa maombi :count ya safari mfululizo. Ingia mtandaoni tena ukiwa tayari.',
            'commission_unpaid' => 'Lipa ada yako ambayo haijalipwa ya KSh :amount ili uingie mtandaoni tena.',
        ],
        'withdrawn' => [
            'title' => 'Ombi la safari limeondolewa',
            'body' => 'Ombi hili la safari halipatikani tena.',
        ],
        'offer' => [
            'title' => 'KSh :fare · :pickup · :pickup_distance m',
            'title_no_address' => 'KSh :fare · mita :pickup_distance hadi abiria',
            'body' => 'Kwenda :dropoff · :distance km',
            'body_no_address' => 'Umbali wa safari: :distance km',
        ],
        'cancelled' => [
            'title' => 'Safari imeghairiwa',
            'passenger' => 'Abiria ameghairi safari.',
            'system' => 'Safari imeghairiwa.',
        ],
        'closed_by_support' => [
            'title' => 'Safari imefungwa na usaidizi',
            'body' => 'Safari yako imewekwa kuwa imekamilika na kamisheni yake imerekodiwa.',
        ],
        'passenger' => [
            'ride_accepted' => [
                'title' => 'Mwendesha yuko njiani: :plate',
                'body' => ':name kwenye :plate anakuja kukuchukua.',
                'body_no_name' => 'Mwendesha wako kwenye :plate anakuja kukuchukua.',
            ],
            'rider_arrived' => [
                'title' => 'Mwendesha amefika: :plate',
                'body' => 'Mwendesha wako anakusubiri mahali pa kuchukuliwa.',
            ],
            'ride_started' => [
                'title' => 'Safari yako imeanza',
                'body' => 'Uko njiani. Nauli ni KES :fare.',
            ],
            'ride_completed' => [
                'title' => 'Safari imekamilika',
                'body' => 'Umefika. Mlipe mwendesha KES :fare.',
                'body_support' => 'Safari yako imewekwa kama imekamilika.',
            ],
            'rider_handed_back' => [
                'title' => 'Tunakutafutia mwendesha mwingine (:plate ameghairi)',
                'body' => 'Mwendesha wako ameghairi. Tunakutafutia mwingine.',
            ],
            'ride_no_rider' => [
                'title' => 'Hakuna mwendesha aliyepatikana',
                'body' => 'Hatukupata mwendesha kwa safari yako. Tafadhali jaribu tena.',
            ],
        ],
        'safety' => [
            'share' => ':name anashiriki nawe safari ya boda ya :brand. Ifuatilie moja kwa moja: :url',
            'sos' => 'SOS kutoka kwa :name kwenye safari ya boda ya :brand. Ona walipo: :url',
            'someone' => 'Mwasiliani wako',
        ],
    ],

    'owner_statement' => [
        'title' => ':day: KES :net imebaki',
        'body' => 'Magari :buses · safari :trips · makusanyo KES :collected, matumizi KES :expenses',
    ],

    'vehicle_alert' => [
        'offline' => [
            'title' => ':plate haionekani tena',
            'body' => 'Haijatuma mahali tangu :time, ikiwa kazini.',
        ],
        'noon' => [
            'title' => ':plate: hakuna makusanyo kufikia saa sita mchana',
            'body' => 'Iko kazini tangu :since bila malipo yoyote.',
        ],
    ],

    'lost_item' => [
        'crew' => [
            'title' => 'Kitu kimesahaulika kwenye :plate',
            'body' => ':category: :description (:when)',
        ],
        'found' => [
            'title' => ':category yako imepatikana',
            'body' => 'Iko :place. Onyesha kumbukumbu :reference ili kuichukua.',
        ],
        'not_found' => [
            'title' => ':category yako haikuwa kwenye :plate',
            'body' => 'Wahudumu walikagua matatu na hawakuikuta.',
        ],
    ],

    'category' => [
        'phone' => 'Simu',
        'wallet' => 'Pochi',
        'bag' => 'Begi',
        'keys' => 'Funguo',
        'id_document' => 'Kitambulisho au hati',
        'clothing' => 'Nguo',
        'umbrella' => 'Mwavuli',
        'other' => 'Kitu',
    ],

    'when' => [
        'today' => 'leo',
        'on' => 'tarehe :date',
    ],

    // Nauli ya QR kwa M-Pesa (PaymentUpdates::push). Sababu ya kushindwa iko
    // kwa Kiingereza tu, kwa hivyo haiwekwi hapa.
    'qr_fare' => [
        'paid' => [
            'title' => 'Nauli imelipwa',
            'body' => 'Umelipa KES :amount kwa :plate · :receipt',
        ],
        'paid_no_receipt' => [
            'title' => 'Nauli imelipwa',
            'body' => 'Umelipa KES :amount kwa :plate',
        ],
        'failed' => [
            'title' => 'Malipo hayakufaulu',
            'body' => 'Malipo ya KES :amount kwa :plate hayakukamilika.',
        ],
    ],
];
