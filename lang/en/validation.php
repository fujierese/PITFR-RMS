<?php

/*
 * FIX-005-DEC11: validation messages call a venue a "facility". Only the display
 * names change; the field names (venue, venues, ...) stay the same. Laravel merges
 * this file over its own validation messages.
 */
return [
    'attributes' => [
        'venue' => 'facility',
        'venue.*' => 'facility',
        'venues' => 'facilities',
        'venues.*' => 'facility',
        'venue_id' => 'facility',
        'venue_name' => 'facility name',
        'venue_participants' => 'facility participants',
        'venue_participants.*' => 'facility participants',
    ],
];
