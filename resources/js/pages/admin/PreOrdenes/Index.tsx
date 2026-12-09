import { Head, Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    Camera,
    CheckCircle2,
    ClipboardList,
    Clock,
    ExternalLink,
    Filter,
    Loader2,
    MessageSquare,
    MoreHorizontal,
    Pencil,
    Phone,
    Plus,
    RefreshCw,
    Search,
    Smartphone,
    Sparkles,
    User,
    Wrench,
    X,
    XCircle,
} from 'lucide-react';
import React, { useEffect, useMemo, useState } from 'react';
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

interface ModeloOption {
    id: number;
    nombre_comercial: string;
    codigo_modelo?: string | null;
    marca_id: number;
}

interface MarcaOption {
    id: number;
    nombre: string;
    modelos: ModeloOption[];
}

interface PreOrdenItem {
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
    device_raw: string;
    device_normalized: string;
    issue: string;
    notes: string;
    marca_id: number | null;
    marca_nombre: string | null;
    marca_match_type: string;
    modelo_id: number | null;
    modelo_nombre: string | null;
    modelo_match_type: string;
    catalog_auto_created: boolean;
    suggestions: {
        marcas: Array<{ id: number; nombre: string; score: number }>;
        modelos: Array<{ id: number; nombre: string; marca_id: number; score: number }>;
    };
    photos_count: number;
    converted_record_id: number | null;
    converted_orden: {
        id: number;
        numero_orden: string;
        estado_orden: string;
    } | null;
    status_changed_by_name: string | null;
}

interface PaginatedPreOrdenes {
    data: PreOrdenItem[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: Array<{ url: string | null; label: string; active: boolean }>;
}

interface Props {
    preOrdenes: PaginatedPreOrdenes;
    stats: {
        total: number;
        draft: number;
        attended: number;
        no_show: number;
        converted: number;
        cancelled: number;
    };
    marcas: MarcaOption[];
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

const STATUS_META: Record<
    PreOrdenItem['status'],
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

function matchBadgeLabel(type: string): { label: string; className: string } | null {
    switch (type) {
        case 'exact':
            return {
                label: 'En catálogo',
                className: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
            };
        case 'alias':
        case 'fuzzy':
            return {
                label: 'Auto-corregido',
                className: 'border-sky-500/30 bg-sky-500/10 text-sky-700 dark:text-sky-300',
            };
        case 'created':
            return {
                label: 'Nuevo en catálogo',
                className: 'border-violet-500/30 bg-violet-500/10 text-violet-700 dark:text-violet-300',
            };
        case 'manual':
            return {
                label: 'Validado',
                className: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
            };
        default:
            return null;
    }
}

export default function PreOrdenesIndex({
    preOrdenes,
    stats,
    marcas: initialMarcas,
    sucursales,
    filters,
}: Props) {
    const [marcasList, setMarcasList] = useState<MarcaOption[]>(initialMarcas);
    const [search, setSearch] = useState(filters.search || '');
    const [statusFilter, setStatusFilter] = useState(filters.status || 'all');
    const [sucursalFilter, setSucursalFilter] = useState(String(filters.sucursal_id || 'all'));
    const [dateFrom, setDateFrom] = useState(filters.date_from || '');
    const [dateTo, setDateTo] = useState(filters.date_to || '');
    const [busyId, setBusyId] = useState<number | null>(null);

    // Edit / Review modal state
    const [editingItem, setEditingItem] = useState<PreOrdenItem | null>(null);
    const [editForm, setEditForm] = useState({
        customer_name: '',
        customer_phone: '',
        device_raw: '',
        issue: '',
        notes: '',
        marca_id: '',
        modelo_id: '',
    });
    const [savingEdit, setSavingEdit] = useState(false);

    // Smart Brand / Model creation with anti-duplicate check
    const [showCreateBrand, setShowCreateBrand] = useState(false);
    const [newBrandName, setNewBrandName] = useState('');
    const [brandSimilar, setBrandSimilar] = useState<Array<{ id: number; nombre: string; score: number }>>([]);
    const [brandCanonical, setBrandCanonical] = useState<string | null>(null);
    const [creatingBrand, setCreatingBrand] = useState(false);

    const [showCreateModel, setShowCreateModel] = useState(false);
    const [newModelName, setNewModelName] = useState('');
    const [modelSimilar, setModelSimilar] = useState<Array<{ id: number; nombre: string; marca_id: number; score: number }>>([]);
    const [modelFormatted, setModelFormatted] = useState<string | null>(null);
    const [creatingModel, setCreatingModel] = useState(false);

    useEffect(() => {
        setMarcasList(initialMarcas);
    }, [initialMarcas]);

    const applyFilters = (overrides?: Partial<{
        status: string;
        search: string;
        sucursal_id: string;
        date_from: string;
        date_to: string;
    }>) => {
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

        router.get('/admin/pre-ordenes', params, {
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
        router.get('/admin/pre-ordenes', {}, { preserveState: true, preserveScroll: true });
    };

    const handleStatusChange = async (
        item: PreOrdenItem,
        nextStatus: 'draft' | 'attended' | 'no_show' | 'cancelled',
    ) => {
        setBusyId(item.id);
        try {
            const res = await fetch(`/admin/pre-ordenes/${item.id}/status`, {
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

            toast.success(`Pre-orden #${item.id} actualizada a ${STATUS_META[nextStatus].label}.`);
            router.reload({ only: ['preOrdenes', 'stats', 'pending_pre_ordenes_count'] });
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Error al actualizar estado.');
        } finally {
            setBusyId(null);
        }
    };

    const handleAutoResolve = async (item: PreOrdenItem) => {
        setBusyId(item.id);
        try {
            const res = await fetch(`/admin/pre-ordenes/${item.id}/resolve-device`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify({ device: item.device_raw }),
            });

            if (!res.ok) {
                const err = await res.json().catch(() => ({}));
                throw new Error(err.message || 'No se pudo analizar el equipo.');
            }

            const data = await res.json();
            const resolved = data.resolved;
            if (resolved?.marca_nombre) {
                toast.success(
                    `Vinculado a ${resolved.marca_nombre}${resolved.modelo_nombre ? ` · ${resolved.modelo_nombre}` : ''}.`,
                );
            } else {
                toast.info('No se detectó una marca clara. Puedes asignarla manualmente.');
            }
            router.reload({ only: ['preOrdenes', 'marcas'] });
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Error al analizar el equipo.');
        } finally {
            setBusyId(null);
        }
    };

    const openEditModal = (item: PreOrdenItem) => {
        setEditingItem(item);
        setEditForm({
            customer_name: item.customer_name || '',
            customer_phone: item.customer_phone || '',
            device_raw: item.device_raw || '',
            issue: item.issue || '',
            notes: item.notes || '',
            marca_id: item.marca_id ? String(item.marca_id) : '',
            modelo_id: item.modelo_id ? String(item.modelo_id) : '',
        });
        setShowCreateBrand(false);
        setShowCreateModel(false);
        setNewBrandName('');
        setNewModelName('');
        setBrandSimilar([]);
        setModelSimilar([]);
        setBrandCanonical(null);
        setModelFormatted(null);
    };

    const selectedEditMarca = useMemo(
        () => marcasList.find((m) => String(m.id) === editForm.marca_id) || null,
        [marcasList, editForm.marca_id],
    );

    // Debounced duplicate check for new brand name
    useEffect(() => {
        if (!showCreateBrand || newBrandName.trim().length < 2) {
            setBrandSimilar([]);
            setBrandCanonical(null);
            return;
        }
        const timer = setTimeout(async () => {
            try {
                const res = await fetch('/admin/pre-ordenes/catalog/check', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    body: JSON.stringify({ marca_nombre: newBrandName.trim() }),
                });
                if (res.ok) {
                    const data = await res.json();
                    setBrandSimilar(data.brand_suggestions || []);
                    setBrandCanonical(data.canonical_marca || null);
                }
            } catch {
                // silent
            }
        }, 280);

        return () => clearTimeout(timer);
    }, [showCreateBrand, newBrandName]);

    // Debounced duplicate check for new model name
    useEffect(() => {
        if (!showCreateModel || !editForm.marca_id || newModelName.trim().length < 2) {
            setModelSimilar([]);
            setModelFormatted(null);
            return;
        }
        const timer = setTimeout(async () => {
            try {
                const res = await fetch('/admin/pre-ordenes/catalog/check', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    body: JSON.stringify({
                        marca_id: Number(editForm.marca_id),
                        modelo_nombre: newModelName.trim(),
                    }),
                });
                if (res.ok) {
                    const data = await res.json();
                    setModelSimilar(data.model_suggestions || []);
                    setModelFormatted(data.formatted_modelo || null);
                }
            } catch {
                // silent
            }
        }, 280);

        return () => clearTimeout(timer);
    }, [showCreateModel, editForm.marca_id, newModelName]);

    const handleCreateBrand = async () => {
        if (!newBrandName.trim()) return;
        setCreatingBrand(true);
        try {
            const res = await fetch('/admin/pre-ordenes/catalog/create-brand', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify({ nombre: newBrandName.trim() }),
            });
            if (!res.ok) {
                throw new Error('No se pudo crear la marca.');
            }
            const data = await res.json();
            const created: MarcaOption = data.marca;

            setMarcasList((prev) => {
                const exists = prev.some((m) => m.id === created.id);
                if (exists) return prev;
                return [...prev, created].sort((a, b) => a.nombre.localeCompare(b.nombre));
            });
            setEditForm((prev) => ({ ...prev, marca_id: String(created.id), modelo_id: '' }));
            setShowCreateBrand(false);
            setNewBrandName('');
            toast.success(
                data.already_existed
                    ? `Se vinculó a la marca existente "${created.nombre}" para evitar duplicados.`
                    : `Marca "${created.nombre}" creada y seleccionada.`,
            );
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Error al crear marca.');
        } finally {
            setCreatingBrand(false);
        }
    };

    const handleCreateModel = async () => {
        if (!editForm.marca_id || !newModelName.trim()) return;
        setCreatingModel(true);
        try {
            const res = await fetch('/admin/pre-ordenes/catalog/create-model', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify({
                    marca_id: Number(editForm.marca_id),
                    nombre_comercial: newModelName.trim(),
                }),
            });
            if (!res.ok) {
                throw new Error('No se pudo crear el modelo.');
            }
            const data = await res.json();
            const created: ModeloOption = data.modelo;

            setMarcasList((prev) =>
                prev.map((m) => {
                    if (m.id !== created.marca_id) return m;
                    const exists = m.modelos.some((mod) => mod.id === created.id);
                    if (exists) return m;
                    return {
                        ...m,
                        modelos: [...m.modelos, created].sort((a, b) =>
                            a.nombre_comercial.localeCompare(b.nombre_comercial),
                        ),
                    };
                }),
            );
            setEditForm((prev) => ({ ...prev, modelo_id: String(created.id) }));
            setShowCreateModel(false);
            setNewModelName('');
            toast.success(
                data.already_existed
                    ? `Se vinculó al modelo existente "${created.nombre_comercial}" para evitar duplicados.`
                    : `Modelo "${created.nombre_comercial}" creado y seleccionado.`,
            );
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Error al crear modelo.');
        } finally {
            setCreatingModel(false);
        }
    };

    const handleSaveEdit = async (andConvert = false) => {
        if (!editingItem) return;
        setSavingEdit(true);
        try {
            const res = await fetch(`/admin/pre-ordenes/${editingItem.id}`, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify({
                    customer_name: editForm.customer_name,
                    customer_phone: editForm.customer_phone,
                    device_raw: editForm.device_raw,
                    issue: editForm.issue,
                    notes: editForm.notes,
                    marca_id: editForm.marca_id ? Number(editForm.marca_id) : null,
                    modelo_id: editForm.modelo_id ? Number(editForm.modelo_id) : null,
                }),
            });

            if (!res.ok) {
                const err = await res.json().catch(() => ({}));
                throw new Error(err.message || 'No se pudieron guardar los cambios.');
            }

            const targetId = editingItem.id;
            const targetContactId = editingItem.contact_id;
            const targetConversationId = editingItem.conversation_id;

            toast.success(`Pre-orden #${targetId} actualizada.`);
            setEditingItem(null);

            if (andConvert) {
                router.visit(
                    `/admin/reparaciones/create?crm_contact_id=${targetContactId}&crm_conversation_id=${targetConversationId}&crm_bot_draft_id=${targetId}`,
                );
                return;
            }

            router.reload({ only: ['preOrdenes', 'marcas'] });
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Error al guardar.');
        } finally {
            setSavingEdit(false);
        }
    };

    const buildCreateOrderHref = (item: PreOrdenItem) =>
        `/admin/reparaciones/create?crm_contact_id=${item.contact_id}&crm_conversation_id=${item.conversation_id}&crm_bot_draft_id=${item.id}`;

    const hasActiveFilters =
        statusFilter !== 'all' ||
        search.trim() !== '' ||
        sucursalFilter !== 'all' ||
        dateFrom !== '' ||
        dateTo !== '';

    return (
        <>
            <Head title="Pre-órdenes del Bot" />

            <div className="flex w-full flex-col gap-5">
                {/* Header */}
                <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <h1 className="flex items-center gap-2.5 text-2xl font-bold tracking-tight">
                            <span className="flex size-9 items-center justify-center rounded-xl bg-primary/10 text-primary">
                                <ClipboardList className="size-5" />
                            </span>
                            Pre-órdenes del Bot
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Solicitudes capturadas por WhatsApp con detección automática de marca y modelo, listas para convertir en órdenes de reparación.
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
                            <Link href="/admin/reparaciones/create">
                                <Wrench className="size-4" />
                                Nueva orden manual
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
                                    placeholder="Buscar cliente, teléfono, equipo o falla..."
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

                {/* Pre-órdenes List */}
                <Card>
                    <CardContent className="p-0">
                        {preOrdenes.data.length === 0 ? (
                            <div className="flex flex-col items-center justify-center px-6 py-16 text-center">
                                <div className="flex size-12 items-center justify-center rounded-full bg-muted">
                                    <ClipboardList className="size-6 text-muted-foreground" />
                                </div>
                                <h3 className="mt-3 text-base font-semibold">No hay pre-órdenes para mostrar</h3>
                                <p className="mt-1 max-w-md text-sm text-muted-foreground">
                                    Cuando un cliente solicite una cotización o pre-orden por WhatsApp y la confirme con el bot, aparecerá automáticamente aquí.
                                </p>
                            </div>
                        ) : (
                            <div className="divide-y">
                                {preOrdenes.data.map((item) => {
                                    const meta = STATUS_META[item.status] || STATUS_META.draft;
                                    const matchBadge = matchBadgeLabel(
                                        item.modelo_id ? item.modelo_match_type : item.marca_match_type,
                                    );
                                    const canCreateOrder =
                                        item.status === 'draft' || item.status === 'attended';
                                    const hasCatalogLink = Boolean(item.marca_id || item.modelo_id);
                                    const displayCatalogName = [item.marca_nombre, item.modelo_nombre]
                                        .filter(Boolean)
                                        .join(' · ');

                                    return (
                                        <div
                                            key={item.id}
                                            className="flex flex-col gap-4 p-4 transition-colors hover:bg-muted/30 lg:flex-row lg:items-center lg:justify-between"
                                        >
                                            {/* Left: Customer & Device & Issue */}
                                            <div className="grid min-w-0 flex-1 grid-cols-1 gap-3 md:grid-cols-12">
                                                {/* Customer Info */}
                                                <div className="space-y-1 md:col-span-3">
                                                    <div className="flex items-center gap-2">
                                                        <span className="text-xs font-mono text-muted-foreground">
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
                                                        {item.photos_count > 0 && (
                                                            <Badge
                                                                variant="outline"
                                                                className="gap-1 border-sky-500/30 bg-sky-500/10 px-1.5 py-0 text-[10px] text-sky-700 dark:text-sky-300"
                                                            >
                                                                <Camera className="size-2.5" />
                                                                {item.photos_count} foto{item.photos_count > 1 ? 's' : ''}
                                                            </Badge>
                                                        )}
                                                    </div>
                                                </div>

                                                {/* Device & Catalog Match */}
                                                <div className="space-y-1.5 md:col-span-4">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <Smartphone className="size-3.5 shrink-0 text-primary" />
                                                        <span className="text-sm font-semibold">
                                                            {displayCatalogName || item.device_raw || 'Equipo no especificado'}
                                                        </span>
                                                        {matchBadge && (
                                                            <Badge
                                                                variant="outline"
                                                                className={cn('px-1.5 py-0 text-[10px]', matchBadge.className)}
                                                            >
                                                                {matchBadge.label}
                                                            </Badge>
                                                        )}
                                                        {!hasCatalogLink && item.device_raw && (
                                                            <Badge
                                                                variant="outline"
                                                                className="border-amber-500/40 bg-amber-500/10 px-1.5 py-0 text-[10px] text-amber-700 dark:text-amber-300"
                                                            >
                                                                Sin vincular
                                                            </Badge>
                                                        )}
                                                    </div>

                                                    {item.device_raw &&
                                                        displayCatalogName &&
                                                        item.device_raw.toLowerCase() !==
                                                            displayCatalogName.replace(' · ', ' ').toLowerCase() && (
                                                            <p className="text-xs text-muted-foreground">
                                                                Cliente escribió:{' '}
                                                                <span className="italic">"{item.device_raw}"</span>
                                                            </p>
                                                        )}

                                                    {!hasCatalogLink && item.device_raw && item.status !== 'converted' && (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            className="h-7 gap-1 text-[11px]"
                                                            disabled={busyId === item.id}
                                                            onClick={() => handleAutoResolve(item)}
                                                        >
                                                            {busyId === item.id ? (
                                                                <Loader2 className="size-3 animate-spin" />
                                                            ) : (
                                                                <Sparkles className="size-3 text-primary" />
                                                            )}
                                                            Detectar y vincular catálogo
                                                        </Button>
                                                    )}
                                                </div>

                                                {/* Issue & Converted Order */}
                                                <div className="space-y-1 md:col-span-5">
                                                    <p className="text-xs font-medium text-muted-foreground uppercase">
                                                        Falla / Solicitud
                                                    </p>
                                                    <p className="line-clamp-2 text-sm text-foreground">
                                                        {item.issue || 'Sin descripción de falla'}
                                                    </p>
                                                    {item.notes && (
                                                        <p className="line-clamp-1 text-xs text-muted-foreground">
                                                            Nota: {item.notes}
                                                        </p>
                                                    )}
                                                    {item.converted_orden && (
                                                        <div className="pt-1">
                                                            <Link
                                                                href={`/admin/reparaciones/${item.converted_orden.id}`}
                                                                className="inline-flex items-center gap-1 rounded-md bg-emerald-500/10 px-2 py-0.5 text-xs font-semibold text-emerald-700 hover:underline dark:text-emerald-300"
                                                            >
                                                                <CheckCircle2 className="size-3.5" />
                                                                Orden #{item.converted_orden.numero_orden}
                                                                <ExternalLink className="size-3" />
                                                            </Link>
                                                        </div>
                                                    )}
                                                </div>
                                            </div>

                                            {/* Right: Actions */}
                                            <div className="flex shrink-0 flex-wrap items-center gap-2 lg:justify-end">
                                                {canCreateOrder && (
                                                    <Button asChild size="sm" className="h-8 gap-1.5 text-xs">
                                                        <Link href={buildCreateOrderHref(item)}>
                                                            <Wrench className="size-3.5" />
                                                            Crear orden
                                                        </Link>
                                                    </Button>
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
                                                                    Cancelar pre-orden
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
                {preOrdenes.last_page > 1 && (
                    <div className="flex flex-col items-center justify-between gap-2 sm:flex-row">
                        <p className="text-xs text-muted-foreground">
                            Mostrando {preOrdenes.from ?? 0}–{preOrdenes.to ?? 0} de {preOrdenes.total} pre-órdenes
                        </p>
                        <div className="flex flex-wrap items-center gap-1">
                            {preOrdenes.links.map((link, idx) => (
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

            {/* Review / Edit Pre-orden Modal with Anti-Duplicate Brand & Model Picker */}
            <Dialog open={Boolean(editingItem)} onOpenChange={(open) => !open && setEditingItem(null)}>
                <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <ClipboardList className="size-5 text-primary" />
                            Revisar Pre-orden #{editingItem?.id}
                        </DialogTitle>
                        <DialogDescription>
                            Verifica o corrige la marca, el modelo y los datos enviados por el cliente antes de crear la orden de reparación.
                        </DialogDescription>
                    </DialogHeader>

                    {editingItem && (
                        <div className="space-y-4 py-2">
                            {/* Customer fields */}
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label>Cliente</Label>
                                    <Input
                                        value={editForm.customer_name}
                                        onChange={(e) =>
                                            setEditForm((prev) => ({ ...prev, customer_name: e.target.value }))
                                        }
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label>Teléfono WhatsApp</Label>
                                    <Input
                                        value={editForm.customer_phone}
                                        onChange={(e) =>
                                            setEditForm((prev) => ({ ...prev, customer_phone: e.target.value }))
                                        }
                                    />
                                </div>
                            </div>

                            {/* Raw device text from customer */}
                            <div className="rounded-lg border bg-muted/30 p-3">
                                <p className="text-xs font-medium text-muted-foreground">
                                    Texto original enviado por el cliente:
                                </p>
                                <p className="mt-0.5 text-sm font-medium">
                                    "{editingItem.device_raw || 'No especificado'}"
                                </p>
                            </div>

                            {/* Brand & Model Selector */}
                            <div className="grid grid-cols-1 gap-4 rounded-xl border p-3.5 sm:grid-cols-2">
                                {/* Brand */}
                                <div className="space-y-2">
                                    <div className="flex items-center justify-between">
                                        <Label>Marca en catálogo</Label>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            className="h-6 gap-1 px-2 text-xs text-primary"
                                            onClick={() => setShowCreateBrand((v) => !v)}
                                        >
                                            <Plus className="size-3" />
                                            Nueva marca
                                        </Button>
                                    </div>
                                    <select
                                        aria-label="Marca"
                                        value={editForm.marca_id}
                                        onChange={(e) =>
                                            setEditForm((prev) => ({
                                                ...prev,
                                                marca_id: e.target.value,
                                                modelo_id: '',
                                            }))
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    >
                                        <option value="">-- Seleccionar marca --</option>
                                        {marcasList.map((m) => (
                                            <option key={m.id} value={String(m.id)}>
                                                {m.nombre}
                                            </option>
                                        ))}
                                    </select>

                                    {showCreateBrand && (
                                        <div className="space-y-2 rounded-lg border bg-muted/40 p-2.5">
                                            <Input
                                                value={newBrandName}
                                                onChange={(e) => setNewBrandName(e.target.value)}
                                                placeholder="Ej. Samsung, Apple, Xiaomi..."
                                                className="h-8 text-xs"
                                            />
                                            {brandCanonical &&
                                                brandCanonical.toLowerCase() !== newBrandName.trim().toLowerCase() && (
                                                    <p className="text-[11px] text-sky-700 dark:text-sky-300">
                                                        Se guardará normalizado como: <strong>{brandCanonical}</strong>
                                                    </p>
                                                )}
                                            {brandSimilar.length > 0 && (
                                                <div className="space-y-1 rounded-md border border-amber-500/40 bg-amber-500/10 p-2 text-[11px]">
                                                    <p className="flex items-center gap-1 font-semibold text-amber-800 dark:text-amber-300">
                                                        <AlertTriangle className="size-3" />
                                                        Marcas similares existentes:
                                                    </p>
                                                    <div className="flex flex-wrap gap-1">
                                                        {brandSimilar.map((s) => (
                                                            <button
                                                                key={s.id}
                                                                type="button"
                                                                onClick={() => {
                                                                    setEditForm((prev) => ({
                                                                        ...prev,
                                                                        marca_id: String(s.id),
                                                                        modelo_id: '',
                                                                    }));
                                                                    setShowCreateBrand(false);
                                                                    setNewBrandName('');
                                                                }}
                                                                className="rounded border bg-background px-2 py-0.5 font-medium hover:border-primary"
                                                            >
                                                                Usar {s.nombre} ({s.score}%)
                                                            </button>
                                                        ))}
                                                    </div>
                                                </div>
                                            )}
                                            <div className="flex justify-end gap-1.5">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    className="h-7 text-xs"
                                                    onClick={() => setShowCreateBrand(false)}
                                                >
                                                    Cancelar
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    className="h-7 text-xs"
                                                    disabled={creatingBrand || newBrandName.trim().length < 2}
                                                    onClick={handleCreateBrand}
                                                >
                                                    {creatingBrand && <Loader2 className="mr-1 size-3 animate-spin" />}
                                                    Guardar marca
                                                </Button>
                                            </div>
                                        </div>
                                    )}
                                </div>

                                {/* Model */}
                                <div className="space-y-2">
                                    <div className="flex items-center justify-between">
                                        <Label>Modelo en catálogo</Label>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            className="h-6 gap-1 px-2 text-xs text-primary"
                                            disabled={!editForm.marca_id}
                                            onClick={() => setShowCreateModel((v) => !v)}
                                        >
                                            <Plus className="size-3" />
                                            Nuevo modelo
                                        </Button>
                                    </div>
                                    <select
                                        aria-label="Modelo"
                                        value={editForm.modelo_id}
                                        disabled={!editForm.marca_id}
                                        onChange={(e) =>
                                            setEditForm((prev) => ({ ...prev, modelo_id: e.target.value }))
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm disabled:opacity-50"
                                    >
                                        <option value="">
                                            {editForm.marca_id
                                                ? '-- Seleccionar modelo --'
                                                : 'Selecciona primero una marca'}
                                        </option>
                                        {(selectedEditMarca?.modelos || []).map((mod) => (
                                            <option key={mod.id} value={String(mod.id)}>
                                                {mod.nombre_comercial}
                                                {mod.codigo_modelo ? ` (${mod.codigo_modelo})` : ''}
                                            </option>
                                        ))}
                                    </select>

                                    {showCreateModel && editForm.marca_id && (
                                        <div className="space-y-2 rounded-lg border bg-muted/40 p-2.5">
                                            <Input
                                                value={newModelName}
                                                onChange={(e) => setNewModelName(e.target.value)}
                                                placeholder="Ej. Galaxy S23 Ultra, iPhone 14 Pro..."
                                                className="h-8 text-xs"
                                            />
                                            {modelFormatted &&
                                                modelFormatted !== newModelName.trim() && (
                                                    <p className="text-[11px] text-sky-700 dark:text-sky-300">
                                                        Formato limpio: <strong>{modelFormatted}</strong>
                                                    </p>
                                                )}
                                            {modelSimilar.length > 0 && (
                                                <div className="space-y-1 rounded-md border border-amber-500/40 bg-amber-500/10 p-2 text-[11px]">
                                                    <p className="flex items-center gap-1 font-semibold text-amber-800 dark:text-amber-300">
                                                        <AlertTriangle className="size-3" />
                                                        Modelos similares existentes:
                                                    </p>
                                                    <div className="flex flex-wrap gap-1">
                                                        {modelSimilar.map((s) => (
                                                            <button
                                                                key={s.id}
                                                                type="button"
                                                                onClick={() => {
                                                                    setEditForm((prev) => ({
                                                                        ...prev,
                                                                        modelo_id: String(s.id),
                                                                    }));
                                                                    setShowCreateModel(false);
                                                                    setNewModelName('');
                                                                }}
                                                                className="rounded border bg-background px-2 py-0.5 font-medium hover:border-primary"
                                                            >
                                                                Usar {s.nombre} ({s.score}%)
                                                            </button>
                                                        ))}
                                                    </div>
                                                </div>
                                            )}
                                            <div className="flex justify-end gap-1.5">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    className="h-7 text-xs"
                                                    onClick={() => setShowCreateModel(false)}
                                                >
                                                    Cancelar
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    className="h-7 text-xs"
                                                    disabled={creatingModel || newModelName.trim().length < 2}
                                                    onClick={handleCreateModel}
                                                >
                                                    {creatingModel && <Loader2 className="mr-1 size-3 animate-spin" />}
                                                    Guardar modelo
                                                </Button>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </div>

                            {/* Issue & Internal Notes */}
                            <div className="space-y-1.5">
                                <Label>Falla / Servicio solicitado</Label>
                                <Textarea
                                    value={editForm.issue}
                                    onChange={(e) =>
                                        setEditForm((prev) => ({ ...prev, issue: e.target.value }))
                                    }
                                    rows={3}
                                />
                            </div>

                            <div className="space-y-1.5">
                                <Label>Notas internas (opcional)</Label>
                                <Textarea
                                    value={editForm.notes}
                                    onChange={(e) =>
                                        setEditForm((prev) => ({ ...prev, notes: e.target.value }))
                                    }
                                    rows={2}
                                    placeholder="Observaciones del asesor, horario estimado de visita..."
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
                                disabled={savingEdit}
                                onClick={() => handleSaveEdit(false)}
                            >
                                {savingEdit && <Loader2 className="mr-1.5 size-4 animate-spin" />}
                                Guardar cambios
                            </Button>
                            <Button
                                type="button"
                                disabled={savingEdit}
                                onClick={() => handleSaveEdit(true)}
                                className="gap-1.5"
                            >
                                <Wrench className="size-4" />
                                Guardar y crear orden
                            </Button>
                        </div>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
