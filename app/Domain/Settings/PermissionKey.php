<?php

declare(strict_types=1);

namespace App\Domain\Settings;

/**
 * Única fuente de verdad para los permisos module.action (AGENTS.md §6, C14).
 * Ningún otro archivo debe escribir estos strings de forma literal.
 */
enum PermissionKey: string
{
    case PosSell = 'pos.sell';
    case PosCloseOwn = 'pos.close-own';
    case PosCloseAny = 'pos.close-any';
    case PurchasingView = 'purchasing.view';
    case PurchasingCreate = 'purchasing.create';
    case PurchasingReceive = 'purchasing.receive';
    case PurchasingVoid = 'purchasing.void';
    case PurchasingManageSuppliers = 'purchasing.manage-suppliers';
    case ButcheryProcess = 'butchery.process';
    case ButcheryManageTemplates = 'butchery.manage-templates';
    case ButcheryVoid = 'butchery.void';
    case InventoryView = 'inventory.view';
    case InventoryRegisterShrinkage = 'inventory.register-shrinkage';
    case InventoryCount = 'inventory.count';
    case CatalogManage = 'catalog.manage';
    case SalesView = 'sales.view';
    case SalesVoid = 'sales.void';
    case SalesReturn = 'sales.return';
    case SalesCreditSell = 'sales.credit-sell';
    case SalesCreditOverride = 'sales.credit-override';
    case ReceivablesView = 'receivables.view';
    case ReceivablesCollect = 'receivables.collect';
    case CustomersManage = 'customers.manage';
    case SettingsManage = 'settings.manage';
    case AuditView = 'audit.view';
    case RolesManage = 'roles.manage';
    case UsersManage = 'users.manage';
    case RatesManage = 'rates.manage';
    case ReportsView = 'reports.view';

    /** Nombre en español para la pantalla de roles; todo caso nuevo debe tener el suyo. */
    public function label(): string
    {
        return match ($this) {
            self::PosSell => 'Vender en el POS',
            self::PosCloseOwn => 'Cerrar su propia caja',
            self::PosCloseAny => 'Cerrar sesiones de caja de otros usuarios',
            self::PurchasingView => 'Ver compras',
            self::PurchasingCreate => 'Crear compras',
            self::PurchasingReceive => 'Recibir compras',
            self::PurchasingVoid => 'Anular compras',
            self::PurchasingManageSuppliers => 'Gestionar proveedores',
            self::ButcheryProcess => 'Procesar despieces',
            self::ButcheryManageTemplates => 'Gestionar plantillas de despiece',
            self::ButcheryVoid => 'Anular despieces',
            self::InventoryView => 'Ver el inventario y el kardex',
            self::InventoryRegisterShrinkage => 'Registrar mermas de inventario',
            self::InventoryCount => 'Realizar conteos físicos de inventario',
            self::CatalogManage => 'Gestionar el catálogo de productos',
            self::SalesView => 'Ver ventas y sesiones de caja',
            self::SalesVoid => 'Anular ventas',
            self::SalesReturn => 'Devolver ventas',
            self::SalesCreditSell => 'Vender a crédito en el POS',
            self::SalesCreditOverride => 'Autorizar exceso de límite de crédito',
            self::ReceivablesView => 'Ver cuentas por cobrar y antigüedad',
            self::ReceivablesCollect => 'Registrar abonos de clientes',
            self::CustomersManage => 'Gestionar clientes',
            self::SettingsManage => 'Gestionar la configuración de la empresa',
            self::AuditView => 'Ver la auditoría',
            self::RolesManage => 'Gestionar roles y permisos',
            self::UsersManage => 'Gestionar usuarios',
            self::RatesManage => 'Registrar tasa BCV',
            self::ReportsView => 'Ver reportes',
        };
    }

    /** Grupo en español con el que se agrupan los permisos en pantalla. */
    public function module(): string
    {
        return match ($this) {
            self::PurchasingView,
            self::PurchasingCreate,
            self::PurchasingReceive,
            self::PurchasingVoid,
            self::PurchasingManageSuppliers => 'Compras',
            self::ButcheryProcess,
            self::ButcheryManageTemplates,
            self::ButcheryVoid => 'Despiece',
            self::InventoryView,
            self::InventoryRegisterShrinkage,
            self::InventoryCount => 'Inventario',
            self::CatalogManage => 'Catálogo',
            self::PosSell,
            self::PosCloseOwn,
            self::PosCloseAny => 'POS',
            self::SalesView,
            self::SalesVoid,
            self::SalesReturn,
            self::SalesCreditSell,
            self::SalesCreditOverride,
            self::ReceivablesView,
            self::ReceivablesCollect,
            self::CustomersManage => 'Ventas',
            self::ReportsView => 'Reportes',
            self::SettingsManage,
            self::AuditView,
            self::RolesManage,
            self::UsersManage,
            self::RatesManage => 'Configuración',
        };
    }
}
