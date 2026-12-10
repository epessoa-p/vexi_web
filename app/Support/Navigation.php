<?php

namespace App\Support;

use App\Models\Company;
use App\Models\User;

/**
 * El menú de navegación de la web: secciones desplegables, cada una con su
 * color e ícono, y dentro los enlaces que el usuario puede abrir (permiso del
 * rol + módulo del plan). La barra lateral y el menú del celular salen de aquí.
 *
 * Los colores son los mismos de la app móvil (lib/ui/sections.dart): cada
 * sección se reconoce por su color en las dos.
 */
final class Navigation
{
    /** key => [nombre, ícono, color] en el orden en que se muestran. */
    public const SECTIONS = [
        'principal' => ['Principal', 'bi-grid-1x2', '#2563eb'],
        'clinica' => ['Clínica', 'bi-heart-pulse', '#059669'],
        'ventas' => ['Ventas y caja', 'bi-cash-stack', '#ea580c'],
        'finanzas' => ['Finanzas', 'bi-bank', '#ca8a04'],
        'comisiones' => ['Comisiones', 'bi-person-check', '#4f46e5'],
        'inventario' => ['Inventario', 'bi-box-seam', '#7c3aed'],
        'compras' => ['Compras', 'bi-bag', '#0d9488'],
        'administracion' => ['Administración', 'bi-people', '#db2777'],
        'configuracion' => ['Configuración', 'bi-sliders', '#475569'],
        'plataforma' => ['Plataforma', 'bi-globe2', '#0891b2'],
    ];

    /**
     * @return array<int, array{key: string, label: string, icon: string, color: string, active: bool,
     *                          items: array<int, array{label: string, icon: string, route: string, url: string, active: bool}>}>
     */
    public static function for(User $user, ?Company $company): array
    {
        $can = fn (string $permission) => $user->hasPermissionInCompany($permission, $company);
        $module = fn (string $module) => $user->is_super_admin || (bool) $company?->planAllows($module);
        // Módulos de una sola veterinaria. El superadmin los ve siempre: si todavía no
        // eligió veterinaria, al abrirlos se le pregunta cuál (RequireTenant).
        $tenant = $company !== null || $user->is_super_admin;
        $use = fn (string $permission, string $mod) => $tenant && $can($permission) && $module($mod);

        $products = $use('products.view', 'inventario');
        $sales = $use('sales.view', 'pos');
        $expenses = $tenant && $can('expenses.view') && ($module('caja') || $module('finanzas'));

        $items = [
            'principal' => [
                ['Dashboard', 'bi-house', 'dashboard', ['dashboard'], true],
                ['Reportes', 'bi-bar-chart-line', 'reports.index', ['reports.*'], $tenant && ($can('reports.view') || $can('reports.finance')) && $module('estadisticas')],
                // Manual de usuario: arma sus temas con este mismo menú (App\Support\Manual).
                ['Manual de usuario', 'bi-book', 'manual.index', ['manual.*'], true],
            ],
            'clinica' => [
                ['Agenda', 'bi-calendar-week', 'appointments.index', ['appointments.*'], $use('appointments.view', 'agenda')],
                ['Sala de espera', 'bi-hourglass-split', 'waiting-room.index', ['waiting-room.*'], $use('appointments.view', 'agenda')],
                ['Consultas', 'bi-clipboard2-pulse', 'consultations.index', ['consultations.*'], $use('consultations.view', 'consultas')],
                ['Hospitalización', 'bi-hospital', 'hospitalizations.index', ['hospitalizations.*'], $use('hospitalizations.view', 'hospitalizacion')],
                ['Laboratorio', 'bi-eyedropper', 'lab.index', ['lab.*'], $use('lab_requests.view', 'laboratorio')],
                ['Vacunación', 'bi-shield-plus', 'health.index', ['health.*', 'vaccinations.*', 'dewormings.*'], $use('vaccinations.view', 'vacunas')],
                ['Clientes', 'bi-people', 'clients.index', ['clients.*'], $tenant && $can('clients.view')],
                ['Mascotas', 'bi-heart-pulse', 'pets.index', ['pets.*'], $tenant && $can('pets.view')],
            ],
            'ventas' => [
                ['Nueva venta', 'bi-cart-plus', 'pos.create', ['pos.*'], $use('sales.create', 'pos')],
                ['Ventas', 'bi-receipt', 'sales.index', ['sales.*'], $sales],
                ['Cuentas por cobrar', 'bi-hourglass', 'receivables.index', ['receivables.*'], $sales],
                ['Caja', 'bi-cash-coin', 'cash.index', ['cash.*'], $use('cash.view', 'caja')],
            ],
            'finanzas' => [
                ['Cuentas', 'bi-bank', 'finance-accounts.index', ['finance-accounts.*'], $use('accounts.view', 'finanzas')],
                ['Gastos', 'bi-wallet2', 'expenses.index', ['expenses.*'], $expenses],
                ['Categorías de gasto', 'bi-tags', 'expense-categories.index', ['expense-categories.*'], $expenses],
            ],
            'comisiones' => [
                ['Comisiones', 'bi-person-check', 'commissions.index', ['commissions.*'], $use('commissions.view', 'comisiones')],
                ['Reglas de comisión', 'bi-sliders', 'commission-rules.index', ['commission-rules.*'], $use('commission_rules.view', 'comisiones')],
            ],
            'inventario' => [
                ['Productos', 'bi-box-seam', 'products.index', ['products.*'], $products],
                ['Movimientos', 'bi-arrow-left-right', 'stock-movements.index', ['stock-movements.*'], $use('inventory.view', 'inventario')],
                ['Vencimientos', 'bi-hourglass-bottom', 'expiry.index', ['expiry.*'], $use('inventory.view', 'inventario')],
            ],
            'compras' => [
                ['Compras', 'bi-bag', 'purchases.index', ['purchases.*'], $use('purchases.view', 'compras')],
                ['Cuentas por pagar', 'bi-hourglass-split', 'payables.index', ['payables.*'], $use('purchases.view', 'compras')],
                ['Proveedores', 'bi-truck', 'suppliers.index', ['suppliers.*'], $tenant && $can('suppliers.view') && ($module('compras') || $module('finanzas'))],
            ],
            'administracion' => [
                ['Cargos', 'bi-briefcase', 'cargos.index', ['cargos.*'], $can('cargos.view')],
                ['Personal', 'bi-person-vcard', 'personal.index', ['personal.*'], $can('personal.view')],
                ['Sucursales', 'bi-diagram-2', 'branches.index', ['branches.*'], $can('branches.view')],
                // Cajas depende del módulo 'caja' (la ruta lo exige con plan:caja; aquí solo se oculta).
                ['Cajas', 'bi-safe', 'cajas.index', ['cajas.*'], $can('cajas.view') && $module('caja')],
            ],
            'configuracion' => [
                ['Servicios', 'bi-card-checklist', 'services.index', ['services.*'], $tenant && $can('services.view')],
                ['Espacios de internación', 'bi-grid-3x3-gap', 'kennels.index', ['kennels.*'], $use('kennels.view', 'hospitalizacion')],
                ['Estudios de laboratorio', 'bi-clipboard2-data', 'lab-studies.index', ['lab-studies.*'], $use('lab_studies.view', 'laboratorio')],
                ['Vacunas', 'bi-capsule', 'vaccines.index', ['vaccines.*'], $use('vaccines.view', 'vacunas')],
                ['Categorías de productos', 'bi-bookmarks', 'product-categories.index', ['product-categories.*'], $products],
                ['Métodos de pago', 'bi-credit-card', 'payment-methods.index', ['payment-methods.*'], $sales],
                ['Especies y razas', 'bi-tags', 'species.index', ['species.*'], $tenant && $can('species.view')],
            ],
            'plataforma' => [
                ['Empresas', 'bi-building', 'companies.index', ['companies.*'], (bool) $user->is_super_admin],
                ['Planes', 'bi-box-seam', 'plans.index', ['plans.*'], (bool) $user->is_super_admin],
                ['Roles', 'bi-shield-lock', 'roles.index', ['roles.*'], (bool) $user->is_super_admin],
                // Las veterinarias crean sus usuarios desde Personal; esta pantalla es del operador.
                ['Usuarios', 'bi-person-gear', 'users.index', ['users.*'], (bool) $user->is_super_admin],
                ['Bloqueos de acceso', 'bi-shield-lock', 'login-locks.index', ['login-locks.*'], (bool) $user->is_super_admin],
            ],
        ];

        $sections = [];
        foreach (self::SECTIONS as $key => [$label, $icon, $color]) {
            $links = [];
            foreach ($items[$key] as [$text, $linkIcon, $route, $patterns, $allowed]) {
                if ($allowed) {
                    $links[] = ['label' => $text, 'icon' => $linkIcon, 'route' => $route, 'url' => route($route), 'active' => request()->routeIs(...$patterns)];
                }
            }

            if ($links !== []) {
                $sections[] = [
                    'key' => $key,
                    'label' => $label,
                    'icon' => $icon,
                    'color' => $color,
                    'active' => in_array(true, array_column($links, 'active'), true),
                    'items' => $links,
                ];
            }
        }

        return $sections;
    }
}
