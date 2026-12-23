<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Create Roles
        $adminRole = Role::firstOrCreate([
            'name' => 'admin',
        ], [
            'display_name' => 'Administrator',
            'description' => 'Full system access with all permissions',
        ]);

        $managerRole = Role::firstOrCreate([
            'name' => 'manager',
        ], [
            'display_name' => 'Manager',
            'description' => 'Access to sales data, reports, and management functions',
        ]);

        $employeeRole = Role::firstOrCreate([
            'name' => 'employee',
        ], [
            'display_name' => 'Employee',
            'description' => 'Basic operational access for daily tasks',
        ]);

        $baristaRole = Role::firstOrCreate([
            'name' => 'barista',
        ], [
            'display_name' => 'Barista',
            'description' => 'Access to coffee KDS system only',
        ]);

        // Create Permissions

        // Product Management Permissions
        $permissions = [
            // Product Management
            [
                'name' => 'products.view',
                'display_name' => 'View Products',
                'description' => 'Can view product listings and details',
                'module' => 'Product Management',
            ],
            [
                'name' => 'products.create',
                'display_name' => 'Create Products',
                'description' => 'Can create new products',
                'module' => 'Product Management',
            ],
            [
                'name' => 'products.edit',
                'display_name' => 'Edit Products',
                'description' => 'Can edit product details',
                'module' => 'Product Management',
            ],
            [
                'name' => 'products.delete',
                'display_name' => 'Delete Products',
                'description' => 'Can delete products',
                'module' => 'Product Management',
            ],
            [
                'name' => 'products.manage_pricing',
                'display_name' => 'Manage Product Pricing',
                'description' => 'Can update product prices and costs',
                'module' => 'Product Management',
            ],
            [
                'name' => 'products.manage_barcodes',
                'display_name' => 'Manage Product Barcodes',
                'description' => 'Can edit product barcodes',
                'module' => 'Product Management',
            ],

            // Sales & Analytics
            [
                'name' => 'sales.view_reports',
                'display_name' => 'View Sales Reports',
                'description' => 'Can view sales reports and summaries',
                'module' => 'Sales & Analytics',
            ],
            [
                'name' => 'sales.view_analytics',
                'display_name' => 'View Sales Analytics',
                'description' => 'Can view analytics dashboards',
                'module' => 'Sales & Analytics',
            ],
            [
                'name' => 'sales.export_data',
                'display_name' => 'Export Sales Data',
                'description' => 'Can export sales data',
                'module' => 'Sales & Analytics',
            ],
            [
                'name' => 'sales.import_data',
                'display_name' => 'Import Sales Data',
                'description' => 'Can import sales data',
                'module' => 'Sales & Analytics',
            ],

            // Delivery Management
            [
                'name' => 'deliveries.view',
                'display_name' => 'View Deliveries',
                'description' => 'Can view delivery listings',
                'module' => 'Delivery Management',
            ],
            [
                'name' => 'deliveries.create',
                'display_name' => 'Create Deliveries',
                'description' => 'Can create new deliveries',
                'module' => 'Delivery Management',
            ],
            [
                'name' => 'deliveries.process',
                'display_name' => 'Process Deliveries',
                'description' => 'Can process and verify deliveries',
                'module' => 'Delivery Management',
            ],
            [
                'name' => 'deliveries.manage',
                'display_name' => 'Manage Deliveries',
                'description' => 'Can edit and delete deliveries',
                'module' => 'Delivery Management',
            ],

            // Label Management
            [
                'name' => 'labels.view',
                'display_name' => 'View Labels',
                'description' => 'Can view label queue',
                'module' => 'Label Management',
            ],
            [
                'name' => 'labels.print',
                'display_name' => 'Print Labels',
                'description' => 'Can print labels',
                'module' => 'Label Management',
            ],
            [
                'name' => 'labels.manage',
                'display_name' => 'Manage Labels',
                'description' => 'Can manage label queue',
                'module' => 'Label Management',
            ],

            // Category Management
            [
                'name' => 'categories.view',
                'display_name' => 'View Categories',
                'description' => 'Can view product categories',
                'module' => 'Category Management',
            ],
            [
                'name' => 'categories.manage',
                'display_name' => 'Manage Categories',
                'description' => 'Can edit category settings',
                'module' => 'Category Management',
            ],
            [
                'name' => 'fruit_veg.manage',
                'display_name' => 'Manage Fruit & Veg',
                'description' => 'Can manage fruit and vegetable module',
                'module' => 'Category Management',
            ],
            [
                'name' => 'coffee.manage',
                'display_name' => 'Manage Coffee',
                'description' => 'Can manage coffee module',
                'module' => 'Category Management',
            ],

            // KDS (Kitchen Display System)
            [
                'name' => 'kds.access',
                'display_name' => 'Access Coffee KDS',
                'description' => 'Can access the coffee kitchen display system',
                'module' => 'KDS',
            ],

            // User Management
            [
                'name' => 'users.view',
                'display_name' => 'View Users',
                'description' => 'Can view user list',
                'module' => 'User Management',
            ],
            [
                'name' => 'users.create',
                'display_name' => 'Create Users',
                'description' => 'Can create new users',
                'module' => 'User Management',
            ],
            [
                'name' => 'users.edit',
                'display_name' => 'Edit Users',
                'description' => 'Can edit user details',
                'module' => 'User Management',
            ],
            [
                'name' => 'users.delete',
                'display_name' => 'Delete Users',
                'description' => 'Can delete users',
                'module' => 'User Management',
            ],
            [
                'name' => 'users.manage_roles',
                'display_name' => 'Manage User Roles',
                'description' => 'Can assign and change user roles',
                'module' => 'User Management',
            ],

            // Customer Invoicing
            [
                'name' => 'customer-invoices.manage',
                'display_name' => 'Manage Customer Invoices',
                'description' => 'Create, issue, view and download customer invoices',
                'module' => 'Customer Invoicing',
            ],

            // Customer Requests (pre-orders / sourcing)
            [
                'name' => 'customer-requests.manage',
                'display_name' => 'Manage Customer Requests',
                'description' => 'Take, edit and progress customer pre-orders and sourcing requests',
                'module' => 'Customer Requests',
            ],

            // Voucher Management
            [
                'name' => 'vouchers.redeem',
                'display_name' => 'Redeem Vouchers',
                'description' => 'Scan a voucher and deduct from its balance at the till',
                'module' => 'Voucher Management',
            ],
            [
                'name' => 'vouchers.manage',
                'display_name' => 'Manage Vouchers',
                'description' => 'Generate, activate and view gift vouchers',
                'module' => 'Voucher Management',
            ],

            // System Settings
            [
                'name' => 'settings.view',
                'display_name' => 'View Settings',
                'description' => 'Can view system settings',
                'module' => 'System Settings',
            ],
            [
                'name' => 'settings.manage',
                'display_name' => 'Manage Settings',
                'description' => 'Can modify system settings',
                'module' => 'System Settings',
            ],
            [
                'name' => 'system.backup',
                'display_name' => 'Create Backups',
                'description' => 'Can create system backups',
                'module' => 'System Settings',
            ],
            [
                'name' => 'system.maintenance',
                'display_name' => 'Maintenance Mode',
                'description' => 'Can enable/disable maintenance mode',
                'module' => 'System Settings',
            ],

            // Till review (also created by 2025_08_11_232011_add_cash_reconciliation_permissions;
            // defined here too so a fresh install can grant it - see below)
            [
                'name' => 'till_review.view',
                'display_name' => 'View Till Receipts',
                'description' => 'Can view till receipts and transactions',
                'module' => 'Financial Management',
            ],

            // Till count (also created by 2026_11_07_000003_grant_cash_reconciliation_to_employees)
            [
                'name' => 'cash_reconciliation.view',
                'display_name' => 'View Cash Reconciliation',
                'description' => 'View the end-of-day till count',
                'module' => 'Cash Management',
            ],
            [
                'name' => 'cash_reconciliation.create',
                'display_name' => 'Create Cash Reconciliation',
                'description' => 'Count the till at the end of the day',
                'module' => 'Cash Management',
            ],
            [
                'name' => 'cash_reconciliation.export',
                'display_name' => 'Export Cash Reconciliation',
                'description' => 'Export till counts to CSV',
                'module' => 'Cash Management',
            ],

            // Shop mode route gating (see 2026_09_23_150000_add_shop_mode_permissions)
            [
                'name' => 'stocking.scan',
                'display_name' => 'Scan and adjust stock',
                'description' => 'Can scan products and adjust stock levels on the shop floor',
                'module' => 'Stock',
            ],
            [
                'name' => 'fruit_veg.operate',
                'display_name' => 'Fruit & veg daily tasks',
                'description' => 'Can run the daily fruit & veg tasks: availability, labels, waste and harvest',
                'module' => 'Category Management',
            ],
            [
                'name' => 'orders.manage',
                'display_name' => 'Manage supplier orders',
                'description' => 'Can generate, compare and approve supplier orders',
                'module' => 'Ordering',
            ],
            [
                'name' => 'invoices.manage',
                'display_name' => 'Manage supplier invoices and RTD',
                'description' => 'Can manage supplier invoices, attachments, RTD and supplier records',
                'module' => 'Accounting',
            ],
            [
                'name' => 'kitchen.manage',
                'display_name' => 'Manage kitchen recipes and orders',
                'description' => 'Can manage kitchen recipes, ingredient profiles and kitchen orders',
                'module' => 'Kitchen',
            ],

            // Shop order review (see 2026_10_06_000001_add_orders_review_permission)
            [
                'name' => 'orders.review',
                'display_name' => 'Review supplier orders in Shop mode',
                'description' => 'Can open draft supplier orders in Shop mode, adjust quantities and export the CSV',
                'module' => 'Ordering',
            ],

            // Till section (see 2026_12_17_000003_add_till_permissions)
            [
                'name' => 'till.use',
                'display_name' => 'Build a basket and send it to the till',
                'description' => 'Can scan or ring up a basket in OS Manager, send it to the till\'s pinned tickets, and update or remove the tickets they sent',
                'module' => 'Till',
            ],
            [
                'name' => 'till.pins.view',
                'display_name' => 'See the till\'s pinned tickets',
                'description' => 'Can list every ticket on the till\'s pinned list, with its contents and total',
                'module' => 'Till',
            ],
            [
                'name' => 'till.pins.store',
                'display_name' => 'Take pinned tickets off the till and put them back',
                'description' => 'Can take a ticket pinned at a till off the pinned list, keeping it in OS Manager, and put a kept ticket back on the till',
                'module' => 'Till',
            ],

            // Coffee stock (see 2026_12_20_000001_create_coffee_stock_tables)
            [
                'name' => 'coffee_stock.use',
                'display_name' => 'Note stock taken for the coffee bar',
                'description' => 'Can record products taken from the shop for the coffee bar, undo a record made today, and correct the count of a product on the coffee list',
                'module' => 'Coffee Stock',
            ],
            [
                'name' => 'coffee_stock.manage',
                'display_name' => 'Choose the coffee stock products',
                'description' => 'Can add products to the coffee stock list and take them off it',
                'module' => 'Coffee Stock',
            ],
        ];

        // Create all permissions
        foreach ($permissions as $permissionData) {
            Permission::firstOrCreate([
                'name' => $permissionData['name'],
            ], $permissionData);
        }

        // Assign permissions to roles

        // Employee Role Permissions
        $employeePermissions = [
            'products.view',
            'deliveries.view',
            'deliveries.process',
            'labels.view',
            'labels.print',
            'categories.view',
            'fruit_veg.manage',
            'coffee.manage',
            'kds.access',
            'vouchers.redeem',
            'customer-requests.manage',
            'stocking.scan',
            'fruit_veg.operate',
            'orders.review',
            'till.use',
            'till.pins.view',
            'till.pins.store',
            'coffee_stock.use',
            // Employees hold this on the live database (granted by the cash
            // reconciliation migration); a fresh install needs it here too.
            'till_review.view',
            // The end-of-day till count is done by whoever closes the till
            // (migration 2026_11_07_000003).
            'cash_reconciliation.view',
            'cash_reconciliation.create',
        ];

        foreach ($employeePermissions as $permission) {
            $employeeRole->givePermissionTo($permission);
        }

        // Manager Role Permissions (includes all employee permissions plus more)
        $managerPermissions = array_merge($employeePermissions, [
            'products.edit',
            'products.manage_pricing',
            'sales.view_reports',
            'sales.view_analytics',
            'sales.export_data',
            'deliveries.create',
            'deliveries.manage',
            'labels.manage',
            'categories.manage',
            'users.view',
            'customer-invoices.manage',
            'vouchers.manage',
            'products.create',
            'cash_reconciliation.export',
            'orders.manage',
            'invoices.manage',
            'kitchen.manage',
            'coffee_stock.manage',
        ]);

        foreach ($managerPermissions as $permission) {
            $managerRole->givePermissionTo($permission);
        }

        // Admin gets all permissions automatically through the HasPermissions trait
        // but we can still assign them explicitly if needed
        $allPermissions = Permission::all();
        foreach ($allPermissions as $permission) {
            $adminRole->givePermissionTo($permission);
        }

        // Barista Role Permissions: the KDS, and noting what the coffee bar takes
        $baristaRole->givePermissionTo('kds.access');
        $baristaRole->givePermissionTo('coffee_stock.use');

        $this->command->info('Roles and permissions created successfully!');
    }
}
