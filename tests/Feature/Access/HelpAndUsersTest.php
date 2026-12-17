<?php

namespace Tests\Feature\Access;

use App\Domain\Access\Permissions;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HelpAndUsersTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        $this->seed(RolesSeeder::class);
        $org = Organization::firstOrCreate(['name' => 'Test org'], ['is_default' => true]);
        $user = User::factory()->create(['organization_id' => $org->id]);
        $user->syncRoles([$role]);

        return $user;
    }

    public function test_uputstvo_pokazuje_samo_module_koje_korisnik_ima(): void
    {
        $this->get('/uputstvo')->assertRedirect('/login');
        $this->actingAs($this->user(Permissions::ROLE_DIREKTOR))->get('/uputstvo')->assertOk()->assertSee('Koliko poreza treba platiti');
        $this->actingAs($this->user(Permissions::ROLE_ADMINISTRACIJA))->get('/uputstvo')->assertOk()
            ->assertSee('Šta radiš svaki dan')->assertSee('Kartica „Za provjeru“')->assertDontSee('/obaveze">Obaveze')->assertDontSee('Koliko poreza treba platiti');
    }

    public function test_samo_direktor_otvara_nalog_zaposlenom(): void
    {
        $data = ['new_name' => 'Nova Osoba', 'new_email' => 'Nova@test.ba', 'new_role' => 'administracija', 'new_password' => 'duga-lozinka-1', 'new_password_confirmation' => 'duga-lozinka-1'];
        $this->actingAs($this->user(Permissions::ROLE_ADMINISTRACIJA))->post('/postavke/korisnici', $data)->assertForbidden();

        $boss = $this->user(Permissions::ROLE_DIREKTOR);
        $this->actingAs($boss)->post('/postavke/korisnici', ['new_password' => 'kratka'] + $data)->assertSessionHasErrors('new_password');
        $this->actingAs($boss)->post('/postavke/korisnici', $data)->assertSessionHasNoErrors();

        $new = User::where('email', 'nova@test.ba')->sole();
        $this->assertSame($boss->organization_id, $new->organization_id);
        $this->assertTrue($new->hasRole('administracija'));
        $this->assertFalse($new->can(Permissions::PAYROLL_VIEW));
        $this->post('/logout');
        $this->post('/login', ['email' => 'nova@test.ba', 'password' => 'duga-lozinka-1'])->assertRedirect();
        $this->assertAuthenticatedAs($new);
    }
}
