import { Head, Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    Clock,
    ExternalLink,
    Filter,
    Loader2,
    MessageSquare,
    Minus,
    MoreHorizontal,
    Pencil,
    Phone,
    Plus,
    RefreshCw,
    Search,
    ShoppingBag,
    ShoppingCart,
    Trash2,
    User,
    X,
    XCircle,
} from 'lucide-react';
import React, { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';

interface CatalogOption {
    id: number;
    type: 'producto' | 'servicio';
    name: string;
    code?: string | null;
    price: number;
    stock: number | null;
}

interface PreVentaLine {
    type: 'producto' | 'servicio';
    id: number;
    name: string;
    price: number;
    quantity: number;
    subtotal: number;
    stock: number | null;
    available: boolean;
    availability_note: string | null;
}

interface PreVentaItem {
    id: number;
    status: 'draft' | 'attended' | 'no_show' | 'converted' | 'cancelled';
    created_at: string | null;
    updated_at: string | null;
    sucursal_id: number | null;
    sucursal_nombre: string | null;
    contact_id: number;
    conversation_id: number;
    customer_name: string;
    customer_phone: string;
    notes: string;
    items: PreVentaLine[];
    subtotal: number;
    currency_symbol: string;
    has_stock_issue: boolean;
    converted_record_id: number | null;
    converted_sale: {
        id: number;
        codigo_ticket: string;
        total: number;
        estado: string;
    } | null;
    status_changed_by_name: string | null;
}

interface PaginatedPreVentas {
    data: PreVentaItem[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: Array<{ url: string | null; label: string; active: boolean }>;
}

interface Props {
    preVentas: PaginatedPreVentas;
    stats: {
        total: number;
        draft: number;
        attended: number;
        no_show: number;
        converted: number;
        cancelled: number;
    };
    currencySymbol: string;
    catalog: {
        productos: CatalogOption[];
        servicios: CatalogOption[];
    };
    sucursales: Array<{ id: number; nombre: string }>;
    filters: {
        status: string;
        search: string;
        sucursal_id: string | number;
        date_from: string;
        date_to: string;
        perPage: number;
    };
}

interface EditableLine {
    type: 'producto' | 'servicio';
    id: number;
    name: string;
    price: number;
    quantity: number;
    stock: number | null;
}

const STATUS_META: Record<
    PreVentaItem['status'],
    { label: string; badgeClass: string; dotClass: string }
> = {
    draft: {
        label: 'Borrador',
        badgeClass: 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300',
        dotClass: 'bg-amber-500',
    },
    attended: {
        label: 'Asistió',
        badgeClass: 'border-blue-500/40 bg-blue-500/10 text-blue-700 dark:text-blue-300',
        dotClass: 'bg-blue-500',
    },
    no_show: {
        label: 'No asistió',
        badgeClass: 'border-orange-500/40 bg-orange-500/10 text-orange-700 dark:text-orange-300',
        dotClass: 'bg-orange-500',
    },
    converted: {
        label: 'Convertida',
        badgeClass: 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
        dotClass: 'bg-emerald-500',
    },
    cancelled: {
        label: 'Cancelada',
        badgeClass: 'border-rose-500/40 bg-rose-500/10 text-rose-700 dark:text-rose-300',
        dotClass: 'bg-rose-500',
    },
};

function getCsrfToken(): string {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta?.getAttribute('content') || '';
}

function formatDate(iso: string | null): string {
    if (!iso) return '—';
    try {
        return new Intl.DateTimeFormat('es', {
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(new Date(iso));
    } catch {
        return iso;
    }
}

export default function PreVentasIndex({
    preVentas,
    stats,
    currencySymbol,
    catalog,
    sucursales,
    filters,
}: Props) {
    const [search, setSearch] = useState(filters.search || '');
    const [statusFilter, setStatusFilter] = useState(filters.status || 'all');
    const [sucursalFilter, setSucursalFilter] = useState(String(filters.sucursal_id || 'all'));
    const [dateFrom, setDateFrom] = useState(filters.date_from || '');
    const [dateTo, setDateTo] = useState(filters.date_to || '');
    const [busyId, setBusyId] = useState<number | null>(null);

    // Review / Edit Modal state
    const [editingItem, setEditingItem] = useState<PreVentaItem | null>(null);
    const [editCustomerName, setEditCustomerName] = useState('');
    const [editCustomerPhone, setEditCustomerPhone] = useState('');
    const [editNotes, setEditNotes] = useState('');
    const [editLines, setEditLines] = useState<EditableLine[]>([]);
    const [catalogSearch, setCatalogSearch] = useState('');
    const [savingEdit, setSavingEdit] = useState(false);

    const allCatalogOptions = useMemo<CatalogOption[]>(
        () => [...(catalog.productos || []), ...(catalog.servicios || [])],
        [catalog],
    );

    const filteredCatalogOptions = useMemo(() => {
        const term = catalogSearch.trim().toLowerCase();
        if (!term) return allCatalogOptions.slice(0, 8);
        return allCatalogOptions
            .filter(
                (item) =>
                    item.name.toLowerCase().includes(term) ||
                    (item.code || '').toLowerCase().includes(term),
            )
            .slice(0, 10);
    }, [allCatalogOptions, catalogSearch]);

    const editSubtotal = useMemo(
        () => editLines.reduce((sum, line) => sum + line.price * line.quantity, 0),
        [editLines],
    );

    const applyFilters = (
        overrides?: Partial<{
            status: string;
            search: string;
            sucursal_id: string;
            date_from: string;
            date_to: string;
        }>,
    ) => {
        const params: Record<string, string> = {
            status: overrides?.status ?? statusFilter,
            search: overrides?.search ?? search,
            sucursal_id: overrides?.sucursal_id ?? sucursalFilter,
            date_from: overrides?.date_from ?? dateFrom,
            date_to: overrides?.date_to ?? dateTo,
        };

        Object.keys(params).forEach((key) => {
            if (!params[key] || params[key] === 'all') {
                delete params[key];
            }
        });

        router.get('/admin/pre-ventas', params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handleResetFilters = () => {
        setSearch('');
        setStatusFilter('all');
        setSucursalFilter('all');
        setDateFrom('');
        setDateTo('');
        router.get('/admin/pre-ventas', {}, { preserveState: true, preserveScroll: true });
    };

    const handleStatusChange = async (
        item: PreVentaItem,
        nextStatus: 'draft' | 'attended' | 'no_show' | 'cancelled',
    ) => {
        setBusyId(item.id);
        try {
            const res = await fetch(`/admin/pre-ventas/${item.id}/status`, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify({ status: nextStatus }),
            });

            if (!res.ok) {
                const err = await res.json().catch(() => ({}));
                throw new Error(err.message || 'No se pudo actualizar el estado.');
            }

            toast.success(`Pre-venta #${item.id} actualizada a ${STATUS_META[nextStatus].label}.`);
            router.reload({ only: ['preVentas', 'stats', 'pending_pre_ventas_count'] });
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Error al actualizar estado.');
        } finally {
            setBusyId(null);
        }
    };

    const openEditModal = (item: PreVentaItem) => {
        setEditingItem(item);
        setEditCustomerName(item.customer_name || '');
        setEditCustomerPhone(item.customer_phone || '');
        setEditNotes(item.notes || '');
        setEditLines(
            item.items.map((line) => ({
                type: line.type,
                id: line.id,
                name: line.name,
                price: line.price,
                quantity: line.quantity,
                stock: line.stock,
            })),
        );
        setCatalogSearch('');
    };

    const handleAddCatalogItem = (option: CatalogOption) => {
        setEditLines((prev) => {
            const idx = prev.findIndex((l) => l.type === option.type && l.id === option.id);
            if (idx >= 0) {
                const updated = [...prev];
                updated[idx] = { ...updated[idx], quantity: updated[idx].quantity + 1 };
                return updated;
            }
            return [
                ...prev,
                {
                    type: option.type,
                    id: option.id,
                    name: option.name,
                    price: option.price,
                    quantity: 1,
                    stock: option.stock,
                },
            ];
        });
    };

    const handleUpdateLineQty = (index: number, delta: number) => {
        setEditLines((prev) =>
            prev.map((line, i) =>
                i === index ? { ...line, quantity: Math.max(1, line.quantity + delta) } : line,
            ),
        );
    };

    const handleRemoveLine = (index: number) => {
        setEditLines((prev) => prev.filter((_, i) => i !== index));
    };

    const handleSaveEdit = async (andGoToPos = false) => {
        if (!editingItem || editLines.length === 0) return;
        setSavingEdit(true);
        try {
            const res = await fetch(`/admin/pre-ventas/${editingItem.id}`, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify({
                    customer_name: editCustomerName,
                    customer_phone: editCustomerPhone,
                    notes: editNotes,
                    items: editLines.map((line) => ({
                        type: line.type,
                        id: line.id,
                        quantity: line.quantity,
                    })),
                }),
            });

            if (!res.ok) {
                const err = await res.json().catch(() => ({}));
                throw new Error(err.message || 'No se pudieron guardar los cambios.');
            }

            const draftId = editingItem.id;
            toast.success(`Pre-venta #${draftId} actualizada.`);
            setEditingItem(null);

            if (andGoToPos) {
                router.visit(`/admin/ventas/terminal?crm_bot_draft_id=${draftId}`);
                return;
            }

            router.reload({ only: ['preVentas', 'stats'] });
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Error al guardar.');
        } finally {
            setSavingEdit(false);
        }
    };

    const hasActiveFilters =
        statusFilter !== 'all' ||
        search.trim() !== '' ||
        sucursalFilter !== 'all' ||
        dateFrom !== '' ||
        dateTo !== '';

    return (
        <>
            <Head title="Pre-ventas del Bot" />

            <div className="flex w-full flex-col gap-5">
                {/* Header */}
                <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <h1 className="flex items-center gap-2.5 text-2xl font-bold tracking-tight">
                            <span className="flex size-9 items-center justify-center rounded-xl bg-primary/10 text-primary">
                                <ShoppingBag className="size-5" />
                            </span>
                            Pre-ventas del Bot
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Pedidos y cotizaciones de productos/servicios capturados por WhatsApp, listos para revisar stock y cobrar en el Terminal POS.
                        </p>
                    </div>
                    <div className="flex items-center gap-2">
                        <Button asChild variant="outline" size="sm" className="gap-1.5">
                            <Link href="/admin/crm-inbox">
                                <MessageSquare className="size-4" />
                                Ir al CRM Inbox
                            </Link>
                        </Button>
                        <Button asChild size="sm" className="gap-1.5">
                            <Link href="/admin/ventas/terminal">
                                <ShoppingCart className="size-4" />
                                Abrir Terminal POS
                            </Link>
                        </Button>
                    </div>
                </div>

                {/* KPI Summary Cards */}
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    {[
                        { key: 'all', label: 'Total', value: stats.total, color: 'text-foreground' },
                        { key: 'draft', label: 'Borradores', value: stats.draft, color: 'text-amber-600 dark:text-amber-400' },
                        { key: 'attended', label: 'Asistió', value: stats.attended, color: 'text-blue-600 dark:text-blue-400' },
                        { key: 'converted', label: 'Convertidas', value: stats.converted, color: 'text-emerald-600 dark:text-emerald-400' },
                        { key: 'no_show', label: 'No asistió', value: stats.no_show, color: 'text-orange-600 dark:text-orange-400' },
                        { key: 'cancelled', label: 'Canceladas', value: stats.cancelled, color: 'text-rose-600 dark:text-rose-400' },
                    ].map((card) => {
                        const isActive = statusFilter === card.key;
                        return (
                            <button
                                key={card.key}
                                type="button"
                                onClick={() => {
                                    setStatusFilter(card.key);
                                    applyFilters({ status: card.key });
                                }}
                                className={cn(
                                    'rounded-xl border bg-card p-3.5 text-left transition-all hover:border-primary/40',
                                    isActive && 'border-primary ring-1 ring-primary/30',
                                )}
                            >
                                <p className="text-xs font-medium text-muted-foreground">{card.label}</p>
                                <p className={cn('mt-1 text-2xl font-bold tabular-nums', card.color)}>
                                    {card.value}
                                </p>
                            </button>
                        );
                    })}
                </div>

                {/* Filters */}
                <Card>
                    <CardContent className="p-4">
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                applyFilters();
                            }}
                            className="grid grid-cols-1 gap-3 md:grid-cols-12"
                        >
                            <div className="relative md:col-span-4">
                                <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Buscar cliente, teléfono o producto..."
                                    className="pl-9"
                                />
                            </div>

                            {sucursales.length > 1 && (
                                <div className="md:col-span-2">
                                    <select
                                        aria-label="Filtrar por sucursal"
                                        value={sucursalFilter}
                                        onChange={(e) => {
                                            setSucursalFilter(e.target.value);
                                            applyFilters({ sucursal_id: e.target.value });
                                        }}
                                        className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    >
                                        <option value="all">Todas las sucursales</option>
                                        {sucursales.map((s) => (
                                            <option key={s.id} value={String(s.id)}>
                                                {s.nombre}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            <div className="md:col-span-2">
                                <Input
                                    type="date"
                                    value={dateFrom}
                                    onChange={(e) => setDateFrom(e.target.value)}
                                    aria-label="Fecha desde"
                                />
                            </div>

                            <div className="md:col-span-2">
                                <Input
                                    type="date"
                                    value={dateTo}
                                    onChange={(e) => setDateTo(e.target.value)}
                                    aria-label="Fecha hasta"
                                />
                            </div>

                            <div className="flex items-center gap-2 md:col-span-2">
                                <Button type="submit" size="sm" className="h-9 flex-1 gap-1.5">
                                    <Filter className="size-3.5" />
                                    Filtrar
                                </Button>
                                {hasActiveFilters && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        className="h-9 px-2.5"
                                        onClick={handleResetFilters}
                                        title="Limpiar filtros"
                                    >
                                        <X className="size-4" />
                                    </Button>
                                )}
                            </div>
                        </form>
                    </CardContent>
                </Card>

                {/* Pre-ventas List */}
                <Card>
                    <CardContent className="p-0">
                        {preVentas.data.length === 0 ? (
                            <div className="flex flex-col items-center justify-center px-6 py-16 text-center">
                                <div className="flex size-12 items-center justify-center rounded-full bg-muted">
                                    <ShoppingBag className="size-6 text-muted-foreground" />
                                </div>
                                <h3 className="mt-3 text-base font-semibold">No hay pre-ventas para mostrar</h3>
                                <p className="mt-1 max-w-md text-sm text-muted-foreground">
                                    Cuando un cliente confirme una pre-venta de productos o servicios desde el bot de WhatsApp, aparecerá automáticamente aquí lista para cobrar en POS.
                                </p>
                            </div>
                        ) : (
                            <div className="divide-y">
                                {preVentas.data.map((item) => {
                                    const meta = STATUS_META[item.status] || STATUS_META.draft;
                                    const canConvertToSale =
                                        (item.status === 'draft' || item.status === 'attended') &&
                                        item.items.length > 0 &&
                                        !item.has_stock_issue;

                                    return (
                                        <div
                                            key={item.id}
                                            className="flex flex-col gap-4 p-4 transition-colors hover:bg-muted/30 lg:flex-row lg:items-center lg:justify-between"
                                        >
                                            <div className="grid min-w-0 flex-1 grid-cols-1 gap-3 md:grid-cols-12">
                                                {/* Customer Info */}
                                                <div className="space-y-1 md:col-span-3">
                                                    <div className="flex items-center gap-2">
                                                        <span className="font-mono text-xs text-muted-foreground">
                                                            #{item.id}
                                                        </span>
                                                        <Badge
                                                            variant="outline"
                                                            className={cn('text-[11px] font-medium', meta.badgeClass)}
                                                        >
                                                            <span className={cn('mr-1.5 size-1.5 rounded-full', meta.dotClass)} />
                                                            {meta.label}
                                                        </Badge>
                                                    </div>
                                                    <p className="flex items-center gap-1.5 truncate text-sm font-semibold">
                                                        <User className="size-3.5 shrink-0 text-muted-foreground" />
                                                        <span className="truncate">{item.customer_name}</span>
                                                    </p>
                                                    <p className="flex items-center gap-1.5 font-mono text-xs text-muted-foreground">
                                                        <Phone className="size-3 shrink-0" />
                                                        {item.customer_phone || 'Sin teléfono'}
                                                    </p>
                                                    <div className="flex flex-wrap items-center gap-2 pt-0.5 text-[11px] text-muted-foreground">
                                                        <span className="flex items-center gap-1">
                                                            <Clock className="size-3" />
                                                            {formatDate(item.created_at)}
                                                        </span>
                                                        {item.sucursal_nombre && (
                                                            <Badge variant="secondary" className="px-1.5 py-0 text-[10px]">
                                                                {item.sucursal_nombre}
                                                            </Badge>
                                                        )}
                                                    </div>
                                                </div>

                                                {/* Items list */}
                                                <div className="space-y-1.5 md:col-span-6">
                                                    <p className="text-xs font-medium text-muted-foreground uppercase">
                                                        Artículos ({item.items.length})
                                                    </p>
                                                    <div className="space-y-1">
                                                        {item.items.map((line, idx) => (
                                                            <div
                                                                key={`${line.type}-${line.id}-${idx}`}
                                                                className="flex flex-wrap items-center justify-between gap-2 rounded-md border bg-background/60 px-2.5 py-1.5 text-xs"
                                                            >
                                                                <div className="flex min-w-0 items-center gap-2">
                                                                    <Badge variant="secondary" className="px-1.5 py-0 text-[10px]">
                                                                        ×{line.quantity}
                                                                    </Badge>
                                                                    <span className="truncate font-medium">{line.name}</span>
                                                                    {!line.available && line.availability_note && (
                                                                        <Badge
                                                                            variant="outline"
                                                                            className="gap-1 border-amber-500/40 bg-amber-500/10 px-1.5 py-0 text-[10px] text-amber-700 dark:text-amber-300"
                                                                        >
                                                                            <AlertTriangle className="size-2.5" />
                                                                            {line.availability_note}
                                                                        </Badge>
                                                                    )}
                                                                </div>
                                                                <span className="shrink-0 font-semibold tabular-nums">
                                                                    {item.currency_symbol}
                                                                    {line.subtotal.toFixed(2)}
                                                                </span>
                                                            </div>
                                                        ))}
                                                    </div>
                                                    {item.notes && (
                                                        <p className="text-xs text-muted-foreground">
                                                            Nota: {item.notes}
                                                        </p>
                                                    )}
                                                </div>

                                                {/* Subtotal & Converted Sale */}
                                                <div className="space-y-1 md:col-span-3">
                                                    <p className="text-xs font-medium text-muted-foreground uppercase">
                                                        Subtotal estimado
                                                    </p>
                                                    <p className="text-xl font-bold tabular-nums">
                                                        {item.currency_symbol}
                                                        {item.subtotal.toFixed(2)}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        Impuestos y descuentos se aplican en POS.
                                                    </p>
                                                    {item.converted_sale && (
                                                        <div className="pt-1">
                                                            <Link
                                                                href="/admin/ventas"
                                                                className="inline-flex items-center gap-1 rounded-md bg-emerald-500/10 px-2 py-0.5 text-xs font-semibold text-emerald-700 hover:underline dark:text-emerald-300"
                                                            >
                                                                <CheckCircle2 className="size-3.5" />
                                                                Ticket {item.converted_sale.codigo_ticket}
                                                                <ExternalLink className="size-3" />
                                                            </Link>
                                                        </div>
                                                    )}
                                                </div>
                                            </div>

                                            {/* Actions */}
                                            <div className="flex shrink-0 flex-wrap items-center gap-2 lg:justify-end">
                                                {(item.status === 'draft' || item.status === 'attended') && (
                                                    canConvertToSale ? (
                                                        <Button asChild size="sm" className="h-8 gap-1.5 text-xs">
                                                            <Link href={`/admin/ventas/terminal?crm_bot_draft_id=${item.id}`}>
                                                                <ShoppingCart className="size-3.5" />
                                                                Cobrar en POS
                                                            </Link>
                                                        </Button>
                                                    ) : (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="secondary"
                                                            className="h-8 gap-1.5 text-xs"
                                                            onClick={() => openEditModal(item)}
                                                            title="Ajusta los artículos sin stock antes de cobrar en POS"
                                                        >
                                                            <AlertTriangle className="size-3.5 text-amber-600" />
                                                            Ajustar stock
                                                        </Button>
                                                    )
                                                )}

                                                {item.status !== 'converted' && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        className="h-8 gap-1.5 text-xs"
                                                        onClick={() => openEditModal(item)}
                                                    >
                                                        <Pencil className="size-3.5" />
                                                        Revisar
                                                    </Button>
                                                )}

                                                <Button
                                                    asChild
                                                    size="sm"
                                                    variant="ghost"
                                                    className="h-8 gap-1 text-xs"
                                                    title="Abrir conversación en CRM Inbox"
                                                >
                                                    <Link href={`/admin/crm-inbox?conversation_id=${item.conversation_id}`}>
                                                        <MessageSquare className="size-3.5" />
                                                        Chat
                                                    </Link>
                                                </Button>

                                                {item.status !== 'converted' && (
                                                    <DropdownMenu>
                                                        <DropdownMenuTrigger asChild>
                                                            <Button
                                                                type="button"
                                                                size="icon"
                                                                variant="ghost"
                                                                className="size-8"
                                                                disabled={busyId === item.id}
                                                            >
                                                                {busyId === item.id ? (
                                                                    <Loader2 className="size-4 animate-spin" />
                                                                ) : (
                                                                    <MoreHorizontal className="size-4" />
                                                                )}
                                                            </Button>
                                                        </DropdownMenuTrigger>
                                                        <DropdownMenuContent align="end">
                                                            {item.status !== 'attended' && (
                                                                <DropdownMenuItem
                                                                    onClick={() => handleStatusChange(item, 'attended')}
                                                                >
                                                                    <CheckCircle2 className="mr-2 size-4 text-blue-600" />
                                                                    Confirmar asistencia
                                                                </DropdownMenuItem>
                                                            )}
                                                            {item.status !== 'no_show' && (
                                                                <DropdownMenuItem
                                                                    onClick={() => handleStatusChange(item, 'no_show')}
                                                                >
                                                                    <Clock className="mr-2 size-4 text-orange-600" />
                                                                    Marcar no asistió
                                                                </DropdownMenuItem>
                                                            )}
                                                            {item.status !== 'draft' && (
                                                                <DropdownMenuItem
                                                                    onClick={() => handleStatusChange(item, 'draft')}
                                                                >
                                                                    <RefreshCw className="mr-2 size-4 text-amber-600" />
                                                                    Volver a borrador
                                                                </DropdownMenuItem>
                                                            )}
                                                            <DropdownMenuSeparator />
                                                            {item.status !== 'cancelled' && (
                                                                <DropdownMenuItem
                                                                    className="text-destructive"
                                                                    onClick={() => handleStatusChange(item, 'cancelled')}
                                                                >
                                                                    <XCircle className="mr-2 size-4" />
                                                                    Cancelar pre-venta
                                                                </DropdownMenuItem>
                                                            )}
                                                        </DropdownMenuContent>
                                                    </DropdownMenu>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* Pagination */}
                {preVentas.last_page > 1 && (
                    <div className="flex flex-col items-center justify-between gap-2 sm:flex-row">
                        <p className="text-xs text-muted-foreground">
                            Mostrando {preVentas.from ?? 0}–{preVentas.to ?? 0} de {preVentas.total} pre-ventas
                        </p>
                        <div className="flex flex-wrap items-center gap-1">
                            {preVentas.links.map((link, idx) => (
                                <Button
                                    key={idx}
                                    size="sm"
                                    variant={link.active ? 'default' : 'outline'}
                                    disabled={!link.url}
                                    className="h-8 min-w-8 px-2.5 text-xs"
                                    onClick={() => link.url && router.visit(link.url, { preserveScroll: true })}
                                    dangerouslySetInnerHTML={{ __html: link.label }}
                                />
                            ))}
                        </div>
                    </div>
                )}
            </div>

            {/* Review / Edit Pre-venta Modal */}
            <Dialog open={Boolean(editingItem)} onOpenChange={(open) => !open && setEditingItem(null)}>
                <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <ShoppingBag className="size-5 text-primary" />
                            Revisar Pre-venta #{editingItem?.id}
                        </DialogTitle>
                        <DialogDescription>
                            Ajusta los artículos, cantidades o datos del cliente antes de abrir el Terminal POS para cobrar.
                        </DialogDescription>
                    </DialogHeader>

                    {editingItem && (
                        <div className="space-y-4 py-2">
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label>Cliente</Label>
                                    <Input
                                        value={editCustomerName}
                                        onChange={(e) => setEditCustomerName(e.target.value)}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label>Teléfono WhatsApp</Label>
                                    <Input
                                        value={editCustomerPhone}
                                        onChange={(e) => setEditCustomerPhone(e.target.value)}
                                    />
                                </div>
                            </div>

                            {/* Current lines */}
                            <div className="space-y-2">
                                <Label>Artículos en la pre-venta</Label>
                                {editLines.length === 0 ? (
                                    <div className="rounded-lg border border-dashed p-4 text-center text-xs text-muted-foreground">
                                        Agrega al menos un producto o servicio del catálogo.
                                    </div>
                                ) : (
                                    <div className="divide-y rounded-xl border">
                                        {editLines.map((line, idx) => (
                                            <div
                                                key={`${line.type}-${line.id}-${idx}`}
                                                className="flex flex-wrap items-center justify-between gap-2 p-2.5 text-sm"
                                            >
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate font-medium">{line.name}</p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {currencySymbol}
                                                        {line.price.toFixed(2)} c/u
                                                        {line.stock !== null && (
                                                            <span
                                                                className={cn(
                                                                    'ml-2',
                                                                    line.stock < line.quantity
                                                                        ? 'font-semibold text-amber-600'
                                                                        : '',
                                                                )}
                                                            >
                                                                · Stock: {line.stock}
                                                            </span>
                                                        )}
                                                    </p>
                                                </div>
                                                <div className="flex items-center gap-1.5">
                                                    <Button
                                                        type="button"
                                                        size="icon"
                                                        variant="outline"
                                                        className="size-7"
                                                        onClick={() => handleUpdateLineQty(idx, -1)}
                                                    >
                                                        <Minus className="size-3" />
                                                    </Button>
                                                    <span className="w-7 text-center text-xs font-semibold tabular-nums">
                                                        {line.quantity}
                                                    </span>
                                                    <Button
                                                        type="button"
                                                        size="icon"
                                                        variant="outline"
                                                        className="size-7"
                                                        onClick={() => handleUpdateLineQty(idx, 1)}
                                                    >
                                                        <Plus className="size-3" />
                                                    </Button>
                                                    <span className="ml-2 w-20 text-right text-xs font-semibold tabular-nums">
                                                        {currencySymbol}
                                                        {(line.price * line.quantity).toFixed(2)}
                                                    </span>
                                                    <Button
                                                        type="button"
                                                        size="icon"
                                                        variant="ghost"
                                                        className="size-7 text-destructive"
                                                        onClick={() => handleRemoveLine(idx)}
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                    </Button>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                                <div className="flex items-center justify-between rounded-lg bg-muted/40 px-3 py-2 text-sm">
                                    <span className="font-medium">Subtotal estimado</span>
                                    <span className="text-base font-bold tabular-nums">
                                        {currencySymbol}
                                        {editSubtotal.toFixed(2)}
                                    </span>
                                </div>
                            </div>

                            {/* Quick add from catalog */}
                            <div className="space-y-2 rounded-xl border p-3">
                                <Label className="text-xs">Agregar producto o servicio del catálogo</Label>
                                <div className="relative">
                                    <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                                    <Input
                                        value={catalogSearch}
                                        onChange={(e) => setCatalogSearch(e.target.value)}
                                        placeholder="Buscar por nombre o SKU..."
                                        className="h-8 pl-8 text-xs"
                                    />
                                </div>
                                <div className="max-h-36 divide-y overflow-y-auto rounded-lg border">
                                    {filteredCatalogOptions.length === 0 ? (
                                        <p className="p-3 text-center text-xs text-muted-foreground">
                                            Sin resultados en catálogo.
                                        </p>
                                    ) : (
                                        filteredCatalogOptions.map((opt) => (
                                            <button
                                                key={`${opt.type}-${opt.id}`}
                                                type="button"
                                                onClick={() => handleAddCatalogItem(opt)}
                                                className="flex w-full items-center justify-between gap-2 px-2.5 py-1.5 text-left text-xs transition-colors hover:bg-muted/60"
                                            >
                                                <div className="min-w-0">
                                                    <span className="font-medium">{opt.name}</span>
                                                    <span className="ml-2 text-[10px] text-muted-foreground uppercase">
                                                        {opt.type}
                                                        {opt.stock !== null ? ` · Stock: ${opt.stock}` : ''}
                                                    </span>
                                                </div>
                                                <span className="flex shrink-0 items-center gap-1 font-semibold text-primary">
                                                    {currencySymbol}
                                                    {opt.price.toFixed(2)}
                                                    <Plus className="size-3" />
                                                </span>
                                            </button>
                                        ))
                                    )}
                                </div>
                            </div>

                            {/* Notes */}
                            <div className="space-y-1.5">
                                <Label>Notas internas (opcional)</Label>
                                <Textarea
                                    value={editNotes}
                                    onChange={(e) => setEditNotes(e.target.value)}
                                    rows={2}
                                    placeholder="Observaciones del asesor o forma de entrega..."
                                />
                            </div>
                        </div>
                    )}

                    <DialogFooter className="gap-2 sm:justify-between">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setEditingItem(null)}
                            disabled={savingEdit}
                        >
                            Cerrar
                        </Button>
                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant="secondary"
                                disabled={savingEdit || editLines.length === 0}
                                onClick={() => handleSaveEdit(false)}
                            >
                                {savingEdit && <Loader2 className="mr-1.5 size-4 animate-spin" />}
                                Guardar cambios
                            </Button>
                            <Button
                                type="button"
                                disabled={savingEdit || editLines.length === 0}
                                onClick={() => handleSaveEdit(true)}
                                className="gap-1.5"
                            >
                                <ShoppingCart className="size-4" />
                                Guardar y cobrar en POS
                            </Button>
                        </div>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
