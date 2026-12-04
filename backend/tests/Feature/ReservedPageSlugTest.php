<?php

namespace Tests\Feature;

use App\Filament\Resources\PageResource\Pages\CreatePage;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReservedPageSlugTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $role = Role::create(['name' => 'editor']);
        foreach (['ViewAny', 'View', 'Create'] as $action) {
            $role->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));
        }
        $user->assignRole($role);
        $this->actingAs($user);

        Filament::setCurrentPanel('admin');
    }

    #[DataProvider('slugs')]
    public function test_top_level_slug_reserved_for_files_is_rejected(string $slug): void
    {
        Livewire::test(CreatePage::class)
            ->fillForm(['title' => 'Files', 'slug' => $slug])
            ->call('create')
            ->assertHasFormErrors(['slug']);
    }

    public static function slugs(): array
    {
        return [['documents'], ['Documents']];
    }

    public function test_other_slugs_are_accepted(): void
    {
        Livewire::test(CreatePage::class)
            ->fillForm(['title' => 'About', 'slug' => 'about'])
            ->call('create')
            ->assertHasNoFormErrors(['slug']);
    }
}
