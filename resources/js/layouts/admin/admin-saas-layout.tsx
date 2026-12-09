import { Link, router, usePage } from '@inertiajs/react';
import {
    Bell,
    Check,
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    ChevronDown,
    Clock,
    ClipboardList,
    Home,
    LayoutDashboard,
    LogOut,
    Mail,
    Monitor,
    Moon,
    Search,
    Settings,
    Shield,
    Sun,
    User,
    Globe,
    Menu,
    X,
    XCircle,
    Activity,
    Link2,
    AlertTriangle,
    CreditCard,
    Star,
    MessageSquare,
    Database,
} from 'lucide-react';
import { Building2, GitBranch, Briefcase, Calendar, Smartphone, Wallet, Boxes, Calculator, Wrench, Package } from 'lucide-react';
import * as React from 'react';
import LanguageToggle from '@/components/language-toggle';
import TemplateCustomizer from '@/components/template-customizer';
import FloatingAssistantWidget from '@/components/Assistant/FloatingAssistantWidget';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useAppearance } from '@/hooks/use-appearance';
import { useInitials } from '@/hooks/use-initials';
import { useTemplateSettings } from '@/hooks/use-template-settings';
import { useTranslate } from '@/hooks/use-translate';
import { cn, toUrl } from '@/lib/utils';
import { dashboard, home, logout } from '@/routes';
import { index as cargosIndex } from '@/routes/admin/cargos';
import { index as departamentosIndex } from '@/routes/admin/departamentos';
import { index as empresasIndex } from '@/routes/admin/empresas';
import { index as dbMonitoringIndex } from '@/routes/admin/monitoring/database';
import { index as paisesIndex } from '@/routes/admin/paises';
import { edit as appearanceEdit } from '@/routes/appearance';
import { edit as profileEdit } from '@/routes/profile';
import { edit as securityEdit } from '@/routes/security';
import { index as sucursalesIndex } from '@/routes/admin/sucursales';
import { index as responsablesIndex } from '@/routes/admin/responsables';
import { index as rolesIndex } from '@/routes/admin/roles';
import { index as usuariosIndex } from '@/routes/admin/usuarios';
import { index as serverMonitoringIndex } from '@/routes/admin/monitoring/server';
import { index as sessionMonitoringIndex } from '@/routes/admin/monitoring/sessions';
import { index as logMonitoringIndex } from '@/routes/admin/monitoring/logs';
import { index as activitiesMonitoringIndex } from '@/routes/admin/monitoring/activities';
import { index as queuesMonitoringIndex } from '@/routes/admin/monitoring/queues';
import { index as tasksMonitoringIndex } from '@/routes/admin/monitoring/tasks';
import { index as integrationsIndex } from '@/routes/admin/integrations';
import type { BreadcrumbItem, NavItem } from '@/types';

type AdminSaasLayoutProps = {
    children: React.ReactNode;
    breadcrumbs?: BreadcrumbItem[];
};

const mainNavItems: NavItem[] = [
    {
        title: 'Dashboard',
        href: dashboard(),
        icon: LayoutDashboard,
    },
];

// We removed settingsNavItems as they are now defined inline in the CollapsibleNavItem component.

function NavItem({ item, collapsed, badgeCount }: { item: NavItem; collapsed: boolean; badgeCount?: number }) {
    const { url } = usePage();
    const active = url.startsWith(item.href as string);
    const { __ } = useTranslate();

    const linkContent = (
        <Link
            href={item.href}
            className={cn(
                'group flex items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-all',
                active
                    ? 'bg-primary/10 text-primary font-semibold'
                    : 'text-sidebar-foreground/70 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
            )}
        >
            <span className="flex items-center gap-3 min-w-0">
                {item.icon && <item.icon className="size-5 shrink-0" />}
                <span
                    className={cn(
                        'whitespace-nowrap transition-opacity duration-300 truncate',
                        collapsed && 'opacity-0',
                    )}
                >
                    {__(item.title)}
                </span>
            </span>
            {!collapsed && typeof badgeCount === 'number' && badgeCount > 0 && (
                <span className="inline-flex min-w-5 items-center justify-center rounded-full bg-emerald-500 px-1.5 py-0.5 text-[11px] font-semibold text-white shrink-0">
                    {badgeCount > 99 ? '99+' : badgeCount}
                </span>
            )}
        </Link>
    );

    return collapsed ? (
        <Tooltip>
            <TooltipTrigger asChild>{linkContent}</TooltipTrigger>
            <TooltipContent side="right">{__(item.title)}</TooltipContent>
        </Tooltip>
    ) : (
        linkContent
    );
}

function CollapsibleNavItem({
    title,
    icon: Icon,
    items,
    collapsed,
}: {
    title: string;
    icon: React.ComponentType<any>;
    items: { title: string; href: string; badgeDot?: boolean; badgeLabel?: string; translate?: boolean }[];
    collapsed: boolean;
}) {
    const { url } = usePage();
    const { __ } = useTranslate();
    const itemTitle = (item: { title: string; translate?: boolean }) =>
        item.translate === false ? item.title : __(item.title);

    const allHrefs = items.map((i) => i.href);
    const checkActive = (itemHref: string) => {
        const cleanUrl = url.split('?')[0];
        if (cleanUrl === itemHref) return true;
        const moreSpecificMatch = allHrefs.some(
            (otherHref) => otherHref !== itemHref && otherHref.length > itemHref.length && cleanUrl.startsWith(otherHref)
        );
        if (moreSpecificMatch) return false;
        return cleanUrl.startsWith(itemHref);
    };

    // Determine if any of the sub-items are active
    const isAnyActive = items.some((item) => checkActive(item.href));
    const hasAlertDot = items.some((item) => item.badgeDot);

    // State to toggle open/closed
    const [isOpen, setIsOpen] = React.useState(isAnyActive);

    // Keep it open if one of the children becomes active
    React.useEffect(() => {
        if (isAnyActive) {
            setIsOpen(true);
        }
    }, [isAnyActive]);

    const handleToggle = (e: React.MouseEvent) => {
        e.preventDefault();
        setIsOpen(!isOpen);
    };

    if (collapsed) {
        return (
            <Tooltip>
                <TooltipTrigger asChild>
                    <button
                        onClick={handleToggle}
                        className={cn(
                            'group relative flex w-full items-center justify-center rounded-lg p-2.5 text-sm font-medium transition-all text-sidebar-foreground/70 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                            isAnyActive && 'bg-primary/10 text-primary'
                        )}
                    >
                        <Icon className="size-5 shrink-0" />
                        {hasAlertDot && (
                            <span className="absolute top-2 right-2 flex h-2 w-2">
                                <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-amber-400 opacity-75" />
                                <span className="relative inline-flex rounded-full h-2 w-2 bg-amber-500" />
                            </span>
                        )}
                    </button>
                </TooltipTrigger>
                <TooltipContent side="right">
                    <div className="flex flex-col gap-1 p-1">
                        <p className="font-semibold text-white border-b border-sidebar-border pb-1 mb-1">{__(title)}</p>
                        {items.map((item, idx) => (
                            <Link
                                key={idx}
                                href={item.href}
                                className={cn(
                                    'text-xs py-1 px-2 rounded hover:bg-sidebar-accent flex items-center justify-between gap-2',
                                    checkActive(item.href) ? 'text-primary font-semibold' : 'text-sidebar-foreground/80'
                                )}
                            >
                                <span>{itemTitle(item)}</span>
                                {item.badgeDot && (
                                    <span className="inline-flex h-2 w-2 rounded-full bg-amber-500 shrink-0" />
                                )}
                            </Link>
                        ))}
                    </div>
                </TooltipContent>
            </Tooltip>
        );
    }

    return (
        <div className="space-y-1">
            <button
                onClick={handleToggle}
                className={cn(
                    'group flex w-full items-center justify-between rounded-lg px-3 py-2.5 text-sm font-medium transition-all text-sidebar-foreground/70 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                    isAnyActive && 'bg-sidebar-accent/30 text-sidebar-foreground/90 font-semibold'
                )}
            >
                <div className="flex items-center gap-3">
                    <Icon className="size-5 shrink-0" />
                    <span className="whitespace-nowrap">{__(title)}</span>
                    {hasAlertDot && !isOpen && (
                        <span className="relative flex h-2 w-2 shrink-0">
                            <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-amber-400 opacity-75" />
                            <span className="relative inline-flex rounded-full h-2 w-2 bg-amber-500" />
                        </span>
                    )}
                </div>
                {isOpen ? (
                    <ChevronDown className="size-4 text-slate-500 group-hover:text-slate-300" />
                ) : (
                    <ChevronRight className="size-4 text-slate-500 group-hover:text-slate-300" />
                )}
            </button>

            {isOpen && (
                <div className="pl-9 space-y-1 transition-all duration-300">
                    {items.map((item, idx) => {
                        const active = checkActive(item.href);

                        return (
                            <Link
                                key={idx}
                                href={item.href}
                                className={cn(
                                    'flex items-center justify-between gap-2 rounded-lg px-3 py-2 text-sm font-medium transition-all',
                                    active
                                        ? 'text-primary font-semibold'
                                        : 'text-sidebar-foreground/60 hover:text-sidebar-accent-foreground'
                                )}
                            >
                                <span>{itemTitle(item)}</span>
                                {item.badgeDot && (
                                    <span
                                        className="inline-flex items-center gap-1 rounded-full bg-amber-500/15 px-1.5 py-0.5 text-[10px] font-semibold text-amber-500 shrink-0"
                                        title={item.badgeLabel || __('Vincular QR')}
                                    >
                                        <span className="h-1.5 w-1.5 rounded-full bg-amber-500 animate-pulse" />
                                        {item.badgeLabel || 'QR'}
                                    </span>
                                )}
                            </Link>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

export default function AdminSaasLayout({
    children,
    breadcrumbs = [],
}: AdminSaasLayoutProps) {
    const page = usePage();
    const { auth, name } = page.props;
    const getInitials = useInitials();
    const {
        settings,
        appearance,
        resolvedAppearance,
        updateAppearance,
        updateSetting
    } = useTemplateSettings();
    const collapsed = settings.collapsed;
    const setCollapsed = (val: boolean) => updateSetting('collapsed', val);
    const [mobileMenuOpen, setMobileMenuOpen] = React.useState(false);
    const { __ } = useTranslate();

    const userPermissions = (auth as any)?.user?.permissions || [];
    const userRoles: string[] = (auth as any)?.user?.roles || [];
    const isSuperAdmin = Boolean(
        (auth as any)?.user?.is_super_admin ||
        userRoles.includes('Super Administrador') ||
        userRoles.includes('super-admin') ||
        userRoles.includes('Super Admin') ||
        (auth as any)?.user?.id === 1
    );
    const isAdmin = Boolean(
        isSuperAdmin ||
        userRoles.includes('Administrador') ||
        userRoles.includes('Admin') ||
        userRoles.includes('admin')
    );
    const isVendedor = Boolean(
        !isAdmin &&
        (userRoles.includes('Vendedor') || userRoles.includes('vendedor') || userRoles.includes('Seller'))
    );
    const isTecnico = Boolean(
        !isAdmin &&
        (userRoles.includes('Técnico') || userRoles.includes('tecnico') || userRoles.includes('Tecnico'))
    );
    const isHybrid = Boolean(!isAdmin && isVendedor && isTecnico);
    const userEmpresaId = (auth as any)?.user?.empresa_id;
    const subData = (page.props as any)?.subscription;
    const isEmpresaExempt = Boolean(
        (auth as any)?.user?.empresa?.is_exempt ||
        userEmpresaId === 1 ||
        isSuperAdmin
    );
    const isExpiredStatus = Boolean(
        subData?.is_expired === true ||
        subData?.status === 'expired' ||
        (auth as any)?.user?.empresa?.subscription_status === 'expired'
    );
    const isSubscriptionExpiredPage = (!isEmpresaExempt && isExpiredStatus) || page.url.includes('/subscription/expired');

    const hasPermission = (permission: string) => {
        if (isSuperAdmin) return true;
        if (permission === 'subscriptions.manage' && userEmpresaId !== 1) {
            return false;
        }
        if (permission.startsWith('contabilidad.') || permission === 'contabilidad.view') {
            return false;
        }
        if (['monitoreo.server', 'monitoreo.view'].includes(permission)) {
            return false;
        }
        if (permission === 'reparaciones.view') {
            return userPermissions.includes('reparaciones.view') || userPermissions.includes('servicios.view') || userPermissions.length === 0;
        }
        if (permission === 'reparaciones.create') {
            return userPermissions.includes('reparaciones.create') || userPermissions.includes('servicios.view') || userPermissions.length === 0;
        }
        return userPermissions.includes(permission);
    };

    const lowStockCount = (page.props as any).low_stock_count as number ?? 0;
    const portalBudgetData = (page.props as any).portal_budget_responses as {
        unread_count: number;
        items: Array<{
            id: number;
            orden_id: number;
            numero_orden: string;
            cliente_nombre: string;
            dispositivo: string;
            costo_estimado: number;
            decision: 'aprobado' | 'rechazado';
            comentario: string;
            created_at: string | null;
            read: boolean;
        }>;
    } | undefined;
    const portalResponses = portalBudgetData?.items ?? [];
    const [locallyReadPortalIds, setLocallyReadPortalIds] = React.useState<number[]>([]);
    const portalUnreadCount = portalResponses.filter(
        (item) => !item.read && !locallyReadPortalIds.includes(item.id),
    ).length;

    const markPortalResponseRead = (historialId?: number) => {
        if (historialId) {
            setLocallyReadPortalIds((prev) =>
                prev.includes(historialId) ? prev : [...prev, historialId],
            );
        } else {
            setLocallyReadPortalIds(portalResponses.map((r) => r.id));
        }

        const csrfToken =
            document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        fetch('/admin/reparaciones/portal-confirmations/mark-read', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify(historialId ? { historial_id: historialId } : {}),
        }).catch(() => {});
    };

    const [notifications, setNotifications] = React.useState<any[]>([]);

    const markAsRead = (id: string) => {
        setNotifications((prev) =>
            prev.map((n) => (n.id === id ? { ...n, read: true } : n)),
        );
    };

    const unreadCount = notifications.filter((n) => !n.read).length + (lowStockCount > 0 ? 1 : 0);

    return (
        <TooltipProvider delayDuration={0}>
            <div className="flex min-h-svh bg-background">
                {/* Mobile sidebar backdrop overlay */}
                {mobileMenuOpen && (
                    <div
                        className="fixed inset-0 z-40 bg-slate-950/60 backdrop-blur-sm lg:hidden transition-opacity"
                        onClick={() => setMobileMenuOpen(false)}
                    />
                )}

                {/* Sidebar */}
                <aside
                    className={cn(
                        'fixed inset-y-0 left-0 z-50 flex flex-col border-r border-sidebar-border bg-sidebar text-sidebar-foreground transition-all duration-300',
                        collapsed ? 'lg:w-0 lg:-translate-x-full lg:opacity-0 lg:pointer-events-none overflow-hidden' : 'lg:w-64 lg:translate-x-0 lg:opacity-100',
                        mobileMenuOpen ? 'translate-x-0' : '-translate-x-full',
                        'w-64 lg:flex',
                    )}
                >


                    {/* Logo area */}
                    <div className="flex h-16 items-center justify-between border-b border-sidebar-border px-4">
                        <Link
                            href={home()}
                            className="flex items-center gap-3 overflow-hidden"
                        >
                            <div className="flex items-center">
                                <img
                                    src="/image/logo/7.png"
                                    alt="Fix Sale"
                                    className="h-9 w-auto max-w-[180px] object-contain dark:block [[data-sidebar=dark]_&]:block hidden"
                                />
                                <img
                                    src="/image/logo/5.png"
                                    alt="Fix Sale"
                                    className="h-9 w-auto max-w-[180px] object-contain dark:hidden [[data-sidebar=dark]_&]:hidden block"
                                />
                            </div>
                        </Link>
                        <Button
                            variant="ghost"
                            size="icon"
                            className="lg:hidden text-slate-400 hover:bg-white/5 hover:text-slate-100"
                            onClick={() => setMobileMenuOpen(false)}
                        >
                            <X className="size-5" />
                        </Button>
                    </div>

                    {/* Search */}
                    {!isSubscriptionExpiredPage && (
                        <div className="px-3 py-4">
                            <div className="relative">
                                <Search className="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-sidebar-foreground/50" />
                                <Input
                                    type="search"
                                    placeholder={collapsed ? '' : 'Buscar...'}
                                    className={cn(
                                        'h-9 border-sidebar-border bg-sidebar-accent/30 pl-9 text-sm text-sidebar-foreground placeholder:text-sidebar-foreground/50 focus-visible:ring-primary',
                                        collapsed && 'w-full pl-9',
                                    )}
                                />
                            </div>
                        </div>
                    )}

                    {/* Navigation */}
                    <nav className="flex-1 min-h-0 overflow-y-auto overflow-x-hidden custom-scrollbar space-y-1 px-3 py-2">
                        {!isSubscriptionExpiredPage && (
                            <>
                                <p
                                    className={cn(
                                        'px-3 pb-2 text-xs font-semibold tracking-wider text-slate-500 uppercase transition-opacity duration-300',
                                        collapsed && 'opacity-0',
                                    )}
                                >
                                    {__('Platform')}
                                </p>
                                {(() => {
                                    const dashboardHref = (isVendedor || isTecnico) ? '/admin/vendedor/dashboard' : dashboard();
                                    return (
                                        <NavItem
                                            item={{
                                                title: 'Dashboard',
                                                href: dashboardHref,
                                                icon: LayoutDashboard,
                                            }}
                                            collapsed={collapsed}
                                        />
                                    );
                                })()}
                                {(isAdmin ||
                                    hasPermission('whatsapp.view') ||
                                    hasPermission('whatsapp.manage') ||
                                    hasPermission('integrations.view') ||
                                    hasPermission('integrations.edit') ||
                                    hasPermission('clientes.view') ||
                                    hasPermission('reparaciones.view') ||
                                    hasPermission('ventas.view')) && (() => {
                                    const canManageCrm = isAdmin || hasPermission('whatsapp.manage') || hasPermission('integrations.edit');
                                    const canOpenWhatsApp = isAdmin || hasPermission('whatsapp.access') || hasPermission('whatsapp.view') || hasPermission('whatsapp.manage');
                                    const crmItems = [
                                        ...(canManageCrm ? [
                                            { title: 'Dashboard', href: '/admin/crm-inbox/dashboard', translate: false },
                                        ] : []),
                                        { title: 'Bandeja', href: '/admin/crm-inbox', translate: false },
                                        ...(canManageCrm ? [
                                            { title: 'Configuración', href: '/admin/crm-inbox/config', translate: false },
                                        ] : []),
                                        ...(canOpenWhatsApp ? [
                                            { title: 'Líneas conectadas', href: '/admin/integrations/whatsapp', translate: false },
                                        ] : []),
                                    ];

                                    return (
                                        <CollapsibleNavItem
                                            title="CRM Inbox"
                                            icon={MessageSquare}
                                            items={crmItems}
                                            collapsed={collapsed}
                                        />
                                    );
                                })()}
                                {(isAdmin ||
                                    hasPermission('reparaciones.view') ||
                                    hasPermission('reparaciones.create') ||
                                    isVendedor ||
                                    isTecnico) && (
                                    <NavItem
                                        item={{
                                            title: 'Pre-órdenes',
                                            href: '/admin/pre-ordenes',
                                            icon: ClipboardList,
                                        }}
                                        collapsed={collapsed}
                                        badgeCount={Number((page.props as any)?.pending_pre_ordenes_count || 0)}
                                    />
                                )}
                                {/* Punto de Venta Group */}
                                {(() => {
                                    const posItems = [
                                        {
                                            title: 'Terminal POS',
                                            href: '/admin/ventas/terminal',
                                            permission: 'ventas.terminal',
                                        },
                                        {
                                            title: 'Historial de Ventas',
                                            href: '/admin/ventas',
                                            permission: 'ventas.view',
                                        },
                                        ...(!isVendedor ? [{
                                            title: 'Flujo de Caja',
                                            href: '/admin/cajas',
                                            permission: 'cajas.view',
                                        }] : []),
                                        {
                                            title: 'Clientes',
                                            href: '/admin/clientes',
                                            permission: 'clientes.view',
                                        },
                                    ].filter(item => hasPermission(item.permission) || (isVendedor && ['/admin/ventas/terminal', '/admin/ventas', '/admin/clientes'].includes(item.href)));

                                    if (posItems.length === 0) return null;

                                    return (
                                        <div className="pt-2">
                                            <CollapsibleNavItem
                                                title="Punto de Venta"
                                                icon={Wallet}
                                                collapsed={collapsed}
                                                items={posItems}
                                            />
                                        </div>
                                    );
                                })()}

                                {/* Productos Group */}
                                {(() => {
                                    const productosItems = [
                                        {
                                            title: 'Inventario',
                                            href: '/admin/productos',
                                            permission: 'productos.view',
                                        },
                                        {
                                            title: 'Alertas de Stock',
                                            href: '/admin/stock-alerts',
                                            permission: 'productos.view',
                                        },
                                        ...(!isVendedor ? [
                                            {
                                                title: 'Ajustes de Stock',
                                                href: '/admin/inventario/ajustes',
                                                permission: 'inventario.view',
                                            },
                                            {
                                                title: 'Kardex de Movimientos',
                                                href: '/admin/inventario/kardex',
                                                permission: 'inventario.view',
                                            },
                                        ] : []),
                                    ].filter(item => hasPermission(item.permission) || (item.title === 'Alertas de Stock' && (hasPermission('ventas.view') || hasPermission('inventario.view'))) || (isVendedor && ['/admin/productos', '/admin/stock-alerts'].includes(item.href)));

                                    if (productosItems.length === 0) return null;

                                    return (
                                        <div className="pt-2">
                                            <CollapsibleNavItem
                                                title="Productos"
                                                icon={Package}
                                                collapsed={collapsed}
                                                items={productosItems}
                                            />
                                        </div>
                                    );
                                })()}

                                {/* Servicio Técnico Group */}
                                {(() => {
                                    const servicioTecnicoItems = [
                                        {
                                            title: 'Taller & Reparaciones',
                                            href: '/admin/reparaciones',
                                            permission: 'reparaciones.view',
                                        },
                                        {
                                            title: 'Nueva Recepción',
                                            href: '/admin/reparaciones/create',
                                            permission: 'reparaciones.create',
                                        },
                                        {
                                            title: 'Catálogo de Servicios',
                                            href: '/admin/servicios',
                                            permission: 'servicios.view',
                                        },
                                        ...((!isVendedor || isTecnico) ? [
                                            {
                                                title: 'Preservicio / Inspección',
                                                href: '/admin/reparaciones/preservicio-config',
                                                permission: 'reparaciones.view',
                                            },
                                            {
                                                title: 'Post reparación',
                                                href: '/admin/reparaciones/post-reparacion',
                                                permission: 'reparaciones.view',
                                            },
                                        ] : []),
                                    ].filter(item => hasPermission(item.permission) || ((isVendedor || isTecnico) && ['/admin/reparaciones', '/admin/reparaciones/create', '/admin/servicios', '/admin/reparaciones/preservicio-config', '/admin/reparaciones/post-reparacion'].includes(item.href)));

                                    if (servicioTecnicoItems.length === 0) return null;

                                    return (
                                        <div className="pt-2">
                                            <CollapsibleNavItem
                                                title="Servicio Técnico"
                                                icon={Wrench}
                                                collapsed={collapsed}
                                                items={servicioTecnicoItems}
                                            />
                                        </div>
                                    );
                                })()}

                                {/* Equipos Group - Oculto solo para Vendedor puro */}
                                {(() => {
                                    if (isVendedor && !isTecnico) return null;

                                    const equiposItems = [
                                        {
                                            title: 'Categorías',
                                            href: '/admin/categorias',
                                            permission: 'categorias.view',
                                        },
                                        {
                                            title: 'Marcas',
                                            href: '/admin/marcas',
                                            permission: 'marcas.view',
                                        },
                                        {
                                            title: 'Familias',
                                            href: '/admin/familias',
                                            permission: 'familias.view',
                                        },
                                        {
                                            title: 'Modelos',
                                            href: '/admin/modelos',
                                            permission: 'modelos.view',
                                        },
                                    ].filter(item => hasPermission(item.permission) || isTecnico);

                                    if (equiposItems.length === 0) return null;

                                    return (
                                        <div className="pt-2">
                                            <CollapsibleNavItem
                                                title="Equipos"
                                                icon={Smartphone}
                                                collapsed={collapsed}
                                                items={equiposItems}
                                            />
                                        </div>
                                    );
                                })()}

                                {/* Administración Group */}
                                {(() => {
                                    if (isVendedor || isTecnico) {
                                        return (
                                            <div className="pt-2">
                                                <CollapsibleNavItem
                                                    title="Administración"
                                                    icon={Briefcase}
                                                    collapsed={collapsed}
                                                    items={[
                                                        {
                                                            title: isHybrid ? 'Comisiones (Ventas & Taller)' : (isTecnico ? 'Comisiones de Taller' : 'Comisiones de Ventas'),
                                                            href: '/admin/comisiones',
                                                        },
                                                    ]}
                                                />
                                            </div>
                                        );
                                    }

                                    const adminItems = [
                                        {
                                            title: 'Empleados',
                                            href: '/admin/empleados',
                                            permission: 'empleados.view',
                                        },
                                        {
                                            title: 'Comisiones por Ventas',
                                            href: '/admin/comisiones',
                                            permission: 'comisiones.view',
                                        },
                                        {
                                            title: 'Metas de Ventas',
                                            href: '/admin/pos/metas',
                                            permission: 'metas.view',
                                        },
                                        {
                                            title: 'Fondo de Mes',
                                            href: '/admin/fondo-mensual',
                                            permission: 'fondo_mensual.view',
                                        },
                                        {
                                            title: 'Nómina',
                                            href: '/admin/nomina',
                                            permission: 'nomina.view',
                                        },
                                        {
                                            title: 'Proveedores',
                                            href: '/admin/proveedores',
                                            permission: 'proveedores.view',
                                        },
                                        {
                                            title: 'Compras de Insumos',
                                            href: '/admin/compras',
                                            permission: 'compras.view',
                                        },
                                        {
                                            title: 'Cuentas por Pagar (CxP)',
                                            href: '/admin/cuentas-por-pagar',
                                            permission: 'compras.cxp',
                                        },
                                        ...(isSuperAdmin ? [{
                                            title: 'Testimonios & Reseñas',
                                            href: '/admin/testimonios',
                                            permission: 'dashboard.view',
                                        }] : []),
                                    ].filter(item => hasPermission(item.permission));

                                    if (adminItems.length === 0) return null;

                                    return (
                                        <div className="pt-2">
                                            <CollapsibleNavItem
                                                title="Administración"
                                                icon={Briefcase}
                                                collapsed={collapsed}
                                                items={adminItems}
                                            />
                                        </div>
                                    );
                                })()}

                                {/* Contabilidad Group - Oculto para Vendedor */}
                                {(() => {
                                    if (isVendedor || !isSuperAdmin) return null;

                                    const contabilidadItems = [
                                        {
                                            title: 'Configuración de Rubro',
                                            href: '/admin/contabilidad/setup',
                                            permission: 'contabilidad.setup',
                                        },
                                        {
                                            title: 'Plan de Cuentas (PUC)',
                                            href: '/admin/contabilidad/plan-cuentas',
                                            permission: 'contabilidad.plan_cuentas',
                                        },
                                        {
                                            title: 'Libro Diario',
                                            href: '/admin/contabilidad/asientos',
                                            permission: 'contabilidad.asientos',
                                        },
                                        {
                                            title: 'Libro Mayor',
                                            href: '/admin/contabilidad/mayor',
                                            permission: 'contabilidad.mayor',
                                        },
                                        {
                                            title: 'Estados Financieros & P&L',
                                            href: '/admin/contabilidad/reportes',
                                            permission: 'contabilidad.reportes',
                                        },
                                        {
                                            title: 'Impuestos & Libros Fiscales',
                                            href: '/admin/contabilidad/impuestos',
                                            permission: 'contabilidad.impuestos',
                                        },
                                    ].filter(item => hasPermission(item.permission));

                                    if (contabilidadItems.length === 0) return null;

                                    return (
                                        <div className="pt-2">
                                            <CollapsibleNavItem
                                                title="Contabilidad"
                                                icon={Calculator}
                                                collapsed={collapsed}
                                                items={contabilidadItems}
                                            />
                                        </div>
                                    );
                                })()}

                                {/* Settings Group - Oculto para Vendedor */}
                                {(() => {
                                    if (isVendedor) return null;

                                    const settingsItems = [
                                        {
                                            title: 'Companies',
                                            href: empresasIndex.url(),
                                            permission: 'empresas.view',
                                        },
                                        {
                                            title: 'Branches',
                                            href: sucursalesIndex.url(),
                                            permission: 'sucursales.view',
                                        },
                                        {
                                            title: 'Countries',
                                            href: paisesIndex.url(),
                                            permission: 'paises.view',
                                        },
                                        {
                                            title: 'Créditos',
                                            href: '/admin/credit-config',
                                            permission: 'credit_config.view',
                                        },
                                        {
                                            title: 'Suscripción',
                                            href: '/admin/monitoring/subscription',
                                            permission: 'subscriptions.view',
                                        },
                                        {
                                            title: 'Gestión Suscripciones',
                                            href: '/admin/monitoring/subscription/manage',
                                            permission: 'subscriptions.manage',
                                        },
                                        {
                                            title: 'Planes & Precios',
                                            href: '/admin/planes',
                                            permission: 'subscriptions.manage',
                                            superAdminOnly: true,
                                        },
                                        {
                                            title: 'Appearance',
                                            href: appearanceEdit().url,
                                            permission: 'empresas.view',
                                        },
                                    ].filter(item => {
                                        if (item.superAdminOnly) {
                                            return isSuperAdmin || auth?.user?.empresa_id === 1;
                                        }
                                        return hasPermission(item.permission);
                                    });

                                    if (settingsItems.length === 0) return null;

                                    return (
                                        <div className="pt-2">
                                            <CollapsibleNavItem
                                                title="Settings"
                                                icon={Settings}
                                                collapsed={collapsed}
                                                items={settingsItems}
                                            />
                                        </div>
                                    );
                                })()}

                                {/* Integrations Group - Oculto para Vendedor */}
                                {(() => {
                                    if (isVendedor) return null;

                                    const whatsappNeedsScan = Boolean((page.props as any)?.whatsapp_needs_scan);

                                    const integrationsItems = [
                                        {
                                            title: 'WhatsApp',
                                            href: '/admin/integrations/whatsapp',
                                            allowed: isAdmin || hasPermission('whatsapp.view') || hasPermission('whatsapp.manage') || hasPermission('integrations.view'),
                                            badgeDot: whatsappNeedsScan,
                                            badgeLabel: 'QR',
                                        },
                                        {
                                            title: 'Catalog',
                                            href: integrationsIndex.url(),
                                            allowed: isAdmin || hasPermission('integrations.view'),
                                        },
                                    ].filter((item) => item.allowed);

                                    if (integrationsItems.length === 0) return null;

                                    return (
                                        <div className="pt-2">
                                            <CollapsibleNavItem
                                                title="Integrations"
                                                icon={Link2}
                                                collapsed={collapsed}
                                                items={integrationsItems}
                                            />
                                        </div>
                                    );
                                })()}

                                {/* Security Group - Oculto para Vendedor */}
                                {(() => {
                                    if (isVendedor) return null;

                                    const securityItems = [
                                        {
                                            title: 'Users',
                                            href: usuariosIndex.url(),
                                            permission: 'users.view',
                                        },
                                        {
                                            title: 'Roles',
                                            href: rolesIndex.url(),
                                            permission: 'roles.view',
                                        },
                                        {
                                            title: 'Bitácora de Auditoría',
                                            href: '/admin/seguridad/bitacora',
                                            permission: 'users.view',
                                        },
                                    ].filter(item => hasPermission(item.permission));

                                    if (securityItems.length === 0) return null;

                                    return (
                                        <div className="pt-2">
                                            <CollapsibleNavItem
                                                title="Security"
                                                icon={Shield}
                                                collapsed={collapsed}
                                                items={securityItems}
                                            />
                                        </div>
                                    );
                                })()}

                                {/* Monitoring Group - Oculto para Vendedor */}
                                {(() => {
                                    if (isVendedor) return null;

                                    const monitoringItems = [
                                        ...(isSuperAdmin ? [
                                            {
                                                title: 'Terminal Artisan',
                                                href: '/admin/monitoring/terminal',
                                                permission: 'monitoreo.server',
                                            },
                                            {
                                                title: 'Server',
                                                href: serverMonitoringIndex.url(),
                                                permission: 'monitoreo.server',
                                            },
                                            {
                                                title: 'System Logs',
                                                href: logMonitoringIndex.url(),
                                                permission: 'monitoreo.view',
                                            },
                                            {
                                                title: 'Queue Monitor',
                                                href: queuesMonitoringIndex.url(),
                                                permission: 'monitoreo.view',
                                            },
                                            {
                                                title: 'Scheduled Tasks',
                                                href: tasksMonitoringIndex.url(),
                                                permission: 'monitoreo.view',
                                            },
                                        ] : []),
                                        {
                                            title: 'Database',
                                            href: dbMonitoringIndex.url(),
                                            permission: 'monitoreo.database',
                                        },
                                        {
                                            title: 'User Sessions',
                                            href: sessionMonitoringIndex.url(),
                                            permission: 'monitoreo.logins',
                                        },
                                        {
                                            title: 'Activity Log',
                                            href: activitiesMonitoringIndex.url(),
                                            permission: 'monitoreo.activities',
                                        },
                                    ].filter(item => hasPermission(item.permission));

                                    if (monitoringItems.length === 0) return null;

                                    return (
                                        <div className="pt-2">
                                            <CollapsibleNavItem
                                                title="Monitoring"
                                                icon={Activity}
                                                collapsed={collapsed}
                                                items={monitoringItems}
                                            />
                                        </div>
                                    );
                                })()}
                            </>
                        )}
                    </nav>

                    {/* Bottom section */}
                    <div className="border-t border-sidebar-border p-3">
                        <div
                            className={cn(
                                'mb-3 flex items-center gap-3 rounded-lg bg-sidebar-accent/50 p-3 transition-all',
                                collapsed && 'justify-center px-2',
                            )}
                        >
                            <Avatar className="size-9 shrink-0 border border-sidebar-border">
                                <AvatarImage
                                    src={auth.user?.avatar}
                                    alt={auth.user?.name}
                                />
                                <AvatarFallback className="bg-primary text-primary-foreground text-xs font-medium">
                                    {getInitials(auth.user?.name ?? '')}
                                </AvatarFallback>
                            </Avatar>
                            <div
                                className={cn(
                                    'min-w-0 flex-1 overflow-hidden transition-opacity duration-300',
                                    collapsed && 'opacity-0',
                                )}
                            >
                                <p className="truncate text-sm font-medium text-sidebar-foreground">
                                    {auth.user?.name}
                                </p>
                                <p className="truncate text-xs text-sidebar-foreground/50">
                                    {auth.user?.email}
                                </p>
                            </div>
                        </div>

                        <div className="flex items-center justify-center">
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="text-sidebar-foreground/60 hover:bg-sidebar-accent hover:text-sidebar-foreground"
                                    >
                                        <Settings className="size-4" />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    side="right"
                                    align="end"
                                    className="w-48"
                                >
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href={profileEdit()}
                                            className="cursor-pointer"
                                        >
                                            <User className="mr-2 size-4" />
                                            {__('Profile')}
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href={securityEdit()}
                                            className="cursor-pointer"
                                        >
                                            <Shield className="mr-2 size-4" />
                                            {__('Security')}
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href={logout()}
                                            method="post"
                                            as="button"
                                            className="w-full cursor-pointer text-destructive focus:text-destructive"
                                        >
                                            <LogOut className="mr-2 size-4" />
                                            {__('Log out')}
                                        </Link>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                    </div>
                </aside>

                {/* Main content area */}
                <div
                    className={cn(
                        'flex flex-1 flex-col transition-all duration-300 min-w-0',
                        collapsed ? 'lg:pl-0' : 'lg:pl-64',
                        'pl-0',
                    )}
                >
                    {/* Top bar */}
                    <header
                        className={cn(
                            'h-16 items-center justify-between gap-2 border-b px-3 sm:px-6 transition-all flex min-w-0 max-w-full overflow-hidden',
                            settings.navbarType === 'sticky' && 'sticky top-0 z-30 bg-background/80 backdrop-blur-xl',
                            settings.navbarType === 'static' && 'relative bg-background',
                            settings.navbarType === 'hidden' && 'hidden'
                        )}
                    >
                        <div className="flex items-center gap-2 sm:gap-3 min-w-0 flex-1">
                            <Button
                                variant="ghost"
                                size="icon"
                                className="text-muted-foreground hover:bg-accent -ml-2 flex"
                                onClick={() => {
                                    if (typeof window !== 'undefined' && window.innerWidth < 1024) {
                                        setMobileMenuOpen(!mobileMenuOpen);
                                    } else {
                                        setCollapsed(!collapsed);
                                    }
                                }}
                                title={collapsed ? __('Mostrar menú') : __('Ocultar menú')}
                            >
                                <Menu className="size-5" />
                            </Button>

                            <nav className="flex items-center gap-2 text-sm text-muted-foreground">
                                <Link
                                    href={home()}
                                    className="flex items-center gap-1 transition-colors hover:text-foreground shrink-0"
                                >
                                    <Home className="size-3.5" />
                                    <span className="hidden sm:inline">{__('Home')}</span>
                                </Link>
                                {breadcrumbs.map((crumb, index) => (
                                    <React.Fragment
                                        key={`${toUrl(crumb.href)}-${index}`}
                                    >
                                        <span className="text-border shrink-0">/</span>
                                        {index === breadcrumbs.length - 1 ? (
                                            <span className="font-medium text-foreground truncate max-w-[120px] sm:max-w-none">
                                                {__(crumb.title)}
                                            </span>
                                        ) : (
                                            <Link
                                                href={crumb.href}
                                                className="hover:text-foreground shrink-0 truncate max-w-[120px] sm:max-w-none"
                                            >
                                                {__(crumb.title)}
                                            </Link>
                                        )}
                                    </React.Fragment>
                                ))}
                            </nav>
                        </div>

                        <div className="flex items-center gap-2">
                            {/* Database & Tenant Connection Status Badge */}
                            {(() => {
                                const tenantConn = (page.props as any).tenant_connection;
                                if (!tenantConn?.database) return null;

                                const dbName = tenantConn.database;
                                const isTenant = tenantConn.is_tenant;
                                const empresaNombre = tenantConn.empresa_nombre;

                                return (
                                    <Tooltip>
                                        <TooltipTrigger asChild>
                                            <div className="hidden sm:flex items-center gap-2 px-3 py-1 rounded-full text-xs font-medium border bg-slate-50/90 dark:bg-slate-900/90 border-slate-200/80 dark:border-slate-800 text-slate-700 dark:text-slate-200 shadow-xs hover:bg-slate-100 dark:hover:bg-slate-800/80 transition-colors cursor-pointer select-none">
                                                <span className="relative flex h-2 w-2">
                                                    <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                                                    <span className="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                                                </span>
                                                <Database className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                                                <span className="font-mono font-bold text-slate-900 dark:text-slate-100 max-w-[160px] truncate">
                                                    {dbName}
                                                </span>
                                                {isTenant && (
                                                    <span className="hidden xl:inline-block text-[10px] px-1.5 py-0.2 rounded bg-indigo-50 dark:bg-indigo-950/60 text-indigo-600 dark:text-indigo-400 font-semibold border border-indigo-200/60 dark:border-indigo-800/40">
                                                        Tenant
                                                    </span>
                                                )}
                                            </div>
                                        </TooltipTrigger>
                                        <TooltipContent side="bottom" className="p-3 max-w-xs space-y-2 text-xs bg-popover text-popover-foreground border shadow-md">
                                            <div className="font-semibold text-sm flex items-center gap-1.5 border-b pb-1">
                                                <Database className="w-4 h-4 text-emerald-500" />
                                                <span>Conexión de Base de Datos</span>
                                            </div>
                                            <div className="grid grid-cols-[auto_1fr] gap-x-2 gap-y-1 text-[11px]">
                                                <span className="text-muted-foreground font-medium">Base de datos:</span>
                                                <span className="font-mono font-bold text-primary">{dbName}</span>

                                                <span className="text-muted-foreground font-medium">Empresa:</span>
                                                <span className="font-medium truncate">{empresaNombre}</span>

                                                <span className="text-muted-foreground font-medium">Esquema:</span>
                                                <span className="text-emerald-600 dark:text-emerald-400 font-medium">
                                                    {isTenant ? 'Inquilino Aislado (Multi-DB)' : 'Base Central (Landlord)'}
                                                </span>

                                                <span className="text-muted-foreground font-medium">Host:</span>
                                                <span className="font-mono">127.0.0.1:3306</span>

                                                <span className="text-muted-foreground font-medium">Estado:</span>
                                                <span className="text-emerald-600 dark:text-emerald-400 font-semibold flex items-center gap-1">
                                                    ● Conectado en vivo
                                                </span>
                                            </div>
                                        </TooltipContent>
                                    </Tooltip>
                                );
                            })()}

                            {/* Subscription Status Badge */}
                            {(() => {
                                const sub = (page.props as any).subscription;
                                if (!sub || sub.is_exempt) return null;
                                return (
                                    <Link href="/admin/monitoring/subscription">
                                        <Badge
                                            variant={sub.status === 'active' ? 'default' : sub.on_trial ? 'outline' : 'destructive'}
                                            className="gap-1.5 font-semibold text-xs cursor-pointer hover:opacity-90 transition-opacity"
                                        >
                                            <Clock className="h-3 w-3" />
                                            {sub.status_label}
                                        </Badge>
                                    </Link>
                                );
                            })()}

                            {/* Language toggle */}
                            <LanguageToggle />

                            {/* Theme toggle */}
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button variant="ghost" size="icon">
                                        {resolvedAppearance === 'dark' ? (
                                            <Moon className="size-5" />
                                        ) : resolvedAppearance === 'light' ? (
                                            <Sun className="size-5" />
                                        ) : (
                                            <Monitor className="size-5" />
                                        )}
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    align="end"
                                    className="w-48"
                                >
                                    <DropdownMenuItem
                                        onClick={() =>
                                            updateAppearance('light')
                                        }
                                        className="cursor-pointer"
                                    >
                                        <Sun className="mr-2 size-4" />
                                        Claro
                                        {appearance === 'light' && (
                                            <Check className="ml-auto size-4" />
                                        )}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        onClick={() => updateAppearance('dark')}
                                        className="cursor-pointer"
                                    >
                                        <Moon className="mr-2 size-4" />
                                        Oscuro
                                        {appearance === 'dark' && (
                                            <Check className="ml-auto size-4" />
                                        )}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        onClick={() =>
                                            updateAppearance('system')
                                        }
                                        className="cursor-pointer"
                                    >
                                        <Monitor className="mr-2 size-4" />
                                        Sistema
                                        {appearance === 'system' && (
                                            <Check className="ml-auto size-4" />
                                        )}
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>

                            {/* Portal Web Budget Confirmations (Mail / Carta) */}
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="relative"
                                        title={__('Confirmaciones de presupuesto desde el portal web')}
                                    >
                                        <Mail className="size-5" />
                                        {portalUnreadCount > 0 && (
                                            <span className="absolute top-1.5 right-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-emerald-600 px-1 text-[10px] font-bold text-white ring-2 ring-background">
                                                {portalUnreadCount > 9
                                                    ? '9+'
                                                    : portalUnreadCount}
                                            </span>
                                        )}
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    align="end"
                                    className="w-80 sm:w-96"
                                >
                                    <div className="flex items-center justify-between px-3 py-2">
                                        <p className="text-sm font-semibold flex items-center gap-1.5">
                                            <Mail className="size-4 text-emerald-600" />
                                            {__('Confirmaciones del Portal')}
                                        </p>
                                        {portalUnreadCount > 0 && (
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                className="h-auto px-2 py-1 text-xs"
                                                onClick={() => markPortalResponseRead()}
                                            >
                                                {__('Marcar todo leído')}
                                            </Button>
                                        )}
                                    </div>
                                    <DropdownMenuSeparator />
                                    <div className="max-h-80 overflow-y-auto divide-y">
                                        {portalResponses.length === 0 ? (
                                            <div className="px-3 py-6 text-center text-sm text-muted-foreground">
                                                {__('Sin confirmaciones recientes del portal web')}
                                            </div>
                                        ) : (
                                            portalResponses.map((item) => {
                                                const isRead =
                                                    item.read ||
                                                    locallyReadPortalIds.includes(item.id);
                                                const isApproved = item.decision === 'aprobado';
                                                return (
                                                    <div
                                                        key={item.id}
                                                        onClick={() => {
                                                            if (!isRead) {
                                                                markPortalResponseRead(item.id);
                                                            }
                                                            router.visit(`/admin/reparaciones/${item.orden_id}`);
                                                        }}
                                                        className={cn(
                                                            'flex items-start gap-3 px-3 py-3 cursor-pointer transition-colors hover:bg-muted/60',
                                                            !isRead &&
                                                                (isApproved
                                                                    ? 'bg-emerald-50/70 dark:bg-emerald-950/30'
                                                                    : 'bg-rose-50/70 dark:bg-rose-950/30'),
                                                        )}
                                                    >
                                                        <div className="mt-0.5 shrink-0">
                                                            {isApproved ? (
                                                                <CheckCircle2 className="size-4 text-emerald-600 dark:text-emerald-400" />
                                                            ) : (
                                                                <XCircle className="size-4 text-rose-600 dark:text-rose-400" />
                                                            )}
                                                        </div>
                                                        <div className="flex-1 min-w-0 space-y-0.5">
                                                            <div className="flex items-center justify-between gap-2">
                                                                <span className="text-xs font-bold truncate">
                                                                    {item.numero_orden} · {item.cliente_nombre}
                                                                </span>
                                                                {!isRead && (
                                                                    <span className="size-2 rounded-full bg-emerald-500 shrink-0" />
                                                                )}
                                                            </div>
                                                            <p
                                                                className={cn(
                                                                    'text-xs font-semibold',
                                                                    isApproved
                                                                        ? 'text-emerald-700 dark:text-emerald-400'
                                                                        : 'text-rose-700 dark:text-rose-400',
                                                                )}
                                                            >
                                                                {isApproved
                                                                    ? __('Aprobó la cotización desde el portal')
                                                                    : __('Rechazó la cotización desde el portal')}
                                                            </p>
                                                            {item.dispositivo && (
                                                                <p className="text-[11px] text-muted-foreground truncate">
                                                                    {item.dispositivo}
                                                                </p>
                                                            )}
                                                            {item.created_at && (
                                                                <p className="text-[10px] text-muted-foreground">
                                                                    {new Date(item.created_at).toLocaleString()}
                                                                </p>
                                                            )}
                                                        </div>
                                                    </div>
                                                );
                                            })
                                        )}
                                    </div>
                                </DropdownMenuContent>
                            </DropdownMenu>

                            {/* Notifications */}
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="relative"
                                    >
                                        <Bell className="size-5" />
                                        {unreadCount > 0 && (
                                            <span className="absolute top-1.5 right-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-destructive px-1 text-[10px] font-medium text-white ring-2 ring-background">
                                                {unreadCount > 9
                                                    ? '9+'
                                                    : unreadCount}
                                            </span>
                                        )}
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    align="end"
                                    className="w-80"
                                >
                                    <div className="flex items-center justify-between px-3 py-2">
                                        <p className="text-sm font-semibold">
                                            {__('Notifications')}
                                        </p>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            className="h-auto px-2 py-1 text-xs"
                                        >
                                            {__('Mark all as read')}
                                        </Button>
                                    </div>
                                    <DropdownMenuSeparator />
                                    <div className="max-h-80 overflow-y-auto">
                                        {/* Low stock alert card */}
                                        {lowStockCount > 0 && (
                                            <Link href="/admin/stock-alerts">
                                                <div className="flex items-start gap-3 px-3 py-3 bg-rose-50 dark:bg-rose-950/30 border-b border-rose-100 dark:border-rose-900 cursor-pointer hover:bg-rose-100/60 dark:hover:bg-rose-950/50 transition-colors">
                                                    <div className="mt-0.5 size-2 rounded-full bg-rose-500 shrink-0" />
                                                    <div className="flex-1 space-y-1 min-w-0">
                                                        <p className="text-sm font-semibold text-rose-700 dark:text-rose-400 flex items-center gap-1.5">
                                                            <AlertTriangle className="w-3.5 h-3.5 shrink-0" />
                                                            {__('Stock bajo detectado')}
                                                        </p>
                                                        <p className="text-xs text-rose-600/80 dark:text-rose-400/80">
                                                            {lowStockCount} {lowStockCount === 1 ? __('producto necesita reabastecimiento') : __('productos necesitan reabastecimiento')}
                                                        </p>
                                                        <p className="text-xs font-medium text-rose-600 dark:text-rose-400 underline underline-offset-2">
                                                            {__('Ver alertas de stock →')}
                                                        </p>
                                                    </div>
                                                </div>
                                            </Link>
                                        )}
                                        {notifications.length === 0 && lowStockCount === 0 ? (
                                            <div className="px-3 py-6 text-center text-sm text-muted-foreground">
                                                {__('No notifications')}
                                            </div>
                                        ) : (
                                            notifications.map(
                                                (notification) => (
                                                    <DropdownMenuItem
                                                        key={notification.id}
                                                        className="cursor-pointer px-3 py-3"
                                                        onClick={() =>
                                                            markAsRead(
                                                                notification.id,
                                                            )
                                                        }
                                                    >
                                                        <div className="flex items-start gap-3">
                                                            <div
                                                                className={cn(
                                                                    'mt-0.5 size-2 rounded-full',
                                                                    notification.read
                                                                        ? 'bg-muted'
                                                                        : 'bg-primary',
                                                                )}
                                                            />
                                                            <div className="flex-1 space-y-1">
                                                                <p className="text-sm font-medium">
                                                                    {__(
                                                                        notification.title,
                                                                    )}
                                                                </p>
                                                                <p className="text-xs text-muted-foreground">
                                                                    {__(
                                                                        notification.message,
                                                                    )}
                                                                </p>
                                                                <p className="text-xs text-muted-foreground">
                                                                    {__(
                                                                        notification.time,
                                                                    )}
                                                                </p>
                                                            </div>
                                                        </div>
                                                    </DropdownMenuItem>
                                                ),
                                            )
                                        )}
                                    </div>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                    </header>

                    {/* Banner de Advertencia de Caja para Administradores */}
                    {(() => {
                        const pageProps = usePage().props as any;
                        const alert = pageProps?.cash_register_alert;
                        if (!alert?.show) return null;

                        return (
                            <div className="bg-amber-500/10 border-b border-amber-500/20 px-6 py-3 text-amber-800 dark:text-amber-300 flex flex-wrap items-center justify-between gap-4">
                                <div className="flex items-center gap-3">
                                    <div className="w-8 h-8 rounded-full bg-amber-500/20 flex items-center justify-center shrink-0 text-amber-600 dark:text-amber-400">
                                        <AlertTriangle className="w-4 h-4" />
                                    </div>
                                    <div>
                                        <p className="text-sm font-bold">
                                            {__('Atención Administrador: Sin Caja Aperturada')}
                                        </p>
                                        <p className="text-xs text-amber-700/80 dark:text-amber-400/80">
                                            {__('No se encuentra ninguna caja aperturada en su empresa para el día de hoy.')}
                                        </p>
                                    </div>
                                </div>
                                <Link
                                    href="/admin/cajas"
                                    className="inline-flex items-center justify-center rounded-md bg-amber-600 px-3.5 py-1.5 text-xs font-bold text-white shadow hover:bg-amber-700 transition-colors"
                                >
                                    <Wallet className="w-3.5 h-3.5 mr-1.5" />
                                    {__('Ir a Flujo de Caja / Aperturar')}
                                </Link>
                            </div>
                        );
                    })()}

                    {/* Page content */}
                    <main
                        className={cn(
                            'flex-1 p-6 lg:p-8',
                            settings.contentWidth === 'compact' ? 'mx-auto max-w-[1200px] w-full' : 'w-full'
                        )}
                    >
                        {children}
                    </main>
                </div>
                <TemplateCustomizer />
                <FloatingAssistantWidget />
            </div>
        </TooltipProvider>
    );
}
