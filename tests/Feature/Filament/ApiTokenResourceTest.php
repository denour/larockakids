<?php

use App\Filament\Resources\ApiTokenResource\Pages\ListApiTokens;
use App\Models\ApiToken;
use App\Models\User;
use Livewire\Livewire;

// Con el login de la API cada dispositivo deja un token personal en esta lista,
// junto a los tokens de app del panel. La columna `user.name` dice de quién es
// cada token personal; los tokens de app no tienen dueño y la dejan vacía.

beforeEach(function () {
    $this->actingAs(User::factory()->create(['name' => 'Admin del panel']));
});

test('api token list shows the owner of each personal token and none for app tokens', function () {
    $owner = User::factory()->create(['name' => 'Ana Propietaria']);
    $personal = ApiToken::generateForUser($owner, 'Laptop de Ana')['token'];
    $app = ApiToken::generate('Integración', ['kids:read'])['token'];

    Livewire::test(ListApiTokens::class)
        ->assertCanSeeTableRecords(collect([$personal, $app]))
        ->assertTableColumnExists('user.name')
        ->assertTableColumnStateSet('user.name', 'Ana Propietaria', $personal)
        ->assertTableColumnStateNotSet('user.name', 'Ana Propietaria', $app)
        ->assertTableColumnStateNotSet('user.name', 'Admin del panel', $app);
});
