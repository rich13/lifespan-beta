<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Science Museum Group people and company dump
    |--------------------------------------------------------------------------
    |
    | Snapshot published at
    | https://coimages.sciencemuseumgroup.org.uk/datasets/index.html
    | Place the JSON where the app container can read it. The default path
    | is inside the project storage directory, which Docker already mounts.
    |
    */

    'people_dump_path' => env(
        'SMG_PEOPLE_DUMP_PATH',
        storage_path('app/smg/smg_people_and_company_records_06_08_2025.json')
    ),

    'collection_base_url' => 'https://collection.sciencemuseumgroup.org.uk',

];
