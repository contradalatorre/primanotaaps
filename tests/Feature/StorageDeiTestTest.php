<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** #95: i test non scrivono nello storage vero: un'anteprima lasciata in `storage/app/private/estratti` faceva fallire un altro test al giro dopo. */
class StorageDeiTestTest extends TestCase
{
    public function test_il_disco_locale_dei_test_non_e_quello_vero(): void
    {
        $this->assertStringStartsNotWith(storage_path('app/private'), Storage::disk('local')->path('estratti/anteprima.json'));
    }
}
