<?php

namespace Database\Seeders;

use App\Models\Module;
use App\Models\User;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

class RoleSeeder extends Seeder
{
    public function run($restaurant)
    {
        // Create global roles (not restaurant-specific)
        $adminRole = Role::create(['name' => 'Admin_'.$restaurant->id, 'display_name' => 'Admin', 'guard_name' => 'web', 'restaurant_id' => $restaurant->id   ]);
        $branchHeadRole = Role::create(['name' => 'Branch Head_'.$restaurant->id, 'display_name' => 'Branch Head', 'guard_name' => 'web', 'restaurant_id' => $restaurant->id]);
        $waiterRole = Role::create(['name' => 'Waiter_'.$restaurant->id, 'display_name' => 'Waiter', 'guard_name' => 'web', 'restaurant_id' => $restaurant->id]);
        $chefRole = Role::create(['name' => 'Chef_'.$restaurant->id, 'display_name' => 'Chef', 'guard_name' => 'web', 'restaurant_id' => $restaurant->id]);

        // Get all module IDs where is_superadmin = 0
        $restaurantModuleIds = Module::where('is_superadmin', 0)->pluck('id')->toArray();
        
        // Get all permissions associated with restaurant modules
        $allPermissions = Permission::whereIn('module_id', $restaurantModuleIds)
            ->pluck('name')
            ->toArray();
            
        $adminRole->syncPermissions($allPermissions);
        $branchHeadRole->syncPermissions($allPermissions);

        // Assign waiter permissions: can create/view/update orders and customers
        $waiterPermissions = Permission::whereIn('name', [
            'Create Order',
            'Show Order',
            'Update Order',
            'Create Customer',
            'Show Customer',
            'Add Discount on POS',
        ])->get();
        $waiterRole->syncPermissions($waiterPermissions);

        // Assign chef permissions: can manage KOT
        $chefPermissions = Permission::whereIn('name', [
            'Manage KOT',
        ])->get();
        $chefRole->syncPermissions($chefPermissions);
        // Restaurant-specific roles will be created when restaurants are created
    }
}
