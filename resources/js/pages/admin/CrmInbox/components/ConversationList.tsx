import {
    Check,
    CheckCircle2,
    Clock,
    Inbox,
    ListChecks,
    MessageSquarePlus,
    Search,
    SlidersHorizontal,
    Tag as TagIcon,
    User,
    UserPlus,
    X,
} from 'lucide-react';
import React, { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { cn } from '@/lib/utils';
import type {
    ConversationCounts,
    ConversationStatus,
    ConversationTab,
    CrmAgent,
    CrmConversation,
    CrmSlaConfig,
    CrmSucursal,
    CrmTag,
} from '../types';
import {
    formatMinutesShort,
    formatPhoneDisplay,
    formatShortTime,
    getAvatarClasses,
    getFirstName,
    getInitials,
    getSlaState,
    stripWhatsAppMarkdown,
} from '../utils';

interface ConversationListProps {
    conversations: CrmConversation[];
    selectedId: number | null;
    onSelect: (conversation: CrmConversation) => void;
    tab: ConversationTab;
    onTabChange: (tab: ConversationTab) => void;
    counts: ConversationCounts;
    search: string;
    onSearchChange: (val: string) => void;
    tagId: string;
    onTagIdChange: (val: string) => void;
    sucursalId: string;
    onSucursalIdChange: (val: string) => void;
    tags: CrmTag[];
    sucursales: CrmSucursal[];
    agents?: CrmAgent[];
    slaConfig?: CrmSlaConfig;
    loading: boolean;
    hasMore: boolean;
    loadingMore: boolean;
    onLoadMore: () => void;
    onOpenNewChat: () => void;
    bulkActionCompleted: number;
    onBulkUpdate?: (payload: {
        conversation_ids: number[];
        action: 'assign' | 'status' | 'add_tag' | 'remove_tag';
        assigned_user_id?: number | null;
        status?: ConversationStatus;
        tag_id?: number;
    }) => Promise<boolean>;
}

const DEFAULT_SLA_CONFIG: CrmSlaConfig = {
    warning_minutes: 10,
    critical_minutes: 30,
};

export default function ConversationList({
    conversations,
    selectedId,
    onSelect,
    tab,
    onTabChange,
    counts,
    search,
    onSearchChange,
    tagId,
    onTagIdChange,
    sucursalId,
    onSucursalIdChange,
    tags,
    sucursales,
    agents = [],
    slaConfig = DEFAULT_SLA_CONFIG,
    loading,
    hasMore,
    loadingMore,
    onLoadMore,
    onOpenNewChat,
    bulkActionCompleted,
    onBulkUpdate,
}: ConversationListProps) {
    const [nowMs, setNowMs] = useState<number>(() => Date.now());
    const [bulkMode, setBulkMode] = useState(false);
    const [selectedIds, setSelectedIds] = useState<number[]>([]);
    const [bulkBusy, setBulkBusy] = useState(false);

    useEffect(() => {
        if (bulkActionCompleted > 0) {
            setSelectedIds([]);
            setBulkMode(false);
        }
    }, [bulkActionCompleted]);

    useEffect(() => {
        const timer = window.setInterval(() => {
            setNowMs(Date.now());
        }, 30000);

        return () => window.clearInterval(timer);
    }, []);

    const toggleBulkSelection = (convId: number) => {
        setSelectedIds((prev) =>
            prev.includes(convId) ? prev.filter((id) => id !== convId) : [...prev, convId],
        );
    };

    const runBulkAction = async (payload: {
        action: 'assign' | 'status' | 'add_tag' | 'remove_tag';
        assigned_user_id?: number | null;
        status?: ConversationStatus;
        tag_id?: number;
    }) => {
        if (!onBulkUpdate || selectedIds.length === 0 || bulkBusy) {
            return;
        }

        setBulkBusy(true);

        try {
            const ok = await onBulkUpdate({
                conversation_ids: selectedIds,
                ...payload,
            });

            if (ok) {
                setSelectedIds([]);
                setBulkMode(false);
            }
        } finally {
            setBulkBusy(false);
        }
    };
    const tabs: { key: ConversationTab; label: string; count: number }[] = [
        { key: 'all', label: 'Todos', count: counts.all },
        { key: 'mine', label: 'Míos', count: counts.mine },
        { key: 'unassigned', label: 'Sin asignar', count: counts.unassigned },
        { key: 'new', label: 'Nuevos', count: counts.new },
        { key: 'due_soon', label: 'Vencen pronto', count: counts.due_soon },
        { key: 'waiting', label: 'Esperando respuesta', count: counts.waiting },
        { key: 'resolved', label: 'Resueltos', count: counts.resolved },
    ];

    const activeFiltersCount = (tagId ? 1 : 0) + (sucursalId ? 1 : 0);
    const activeTag = tags.find((t) => String(t.id) === tagId);
    const activeSucursal = sucursales.find((s) => String(s.id) === sucursalId);

    const clearFilters = () => {
        onTagIdChange('');
        onSucursalIdChange('');
    };

    return (
        <div className="flex h-full flex-col bg-card">
            {/* Cabecera y búsqueda */}
            <div className="space-y-3 p-3.5 pb-2.5">
                <div className="flex items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <h2 className="text-sm font-semibold tracking-tight">Conversaciones</h2>
                        {counts.unread_total > 0 && (
                            <span className="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-emerald-500 px-1.5 text-[11px] font-semibold text-white tabular-nums">
                                {counts.unread_total > 99 ? '99+' : counts.unread_total}
                            </span>
                        )}
                    </div>

                    <div className="flex items-center gap-1.5">
                        {onBulkUpdate && (
                            <Button
                                type="button"
                                size="icon"
                                variant={bulkMode ? 'secondary' : 'outline'}
                                className={cn(
                                    'h-8 w-8',
                                    bulkMode &&
                                        'border-emerald-500/40 bg-emerald-500/15 text-emerald-700 dark:text-emerald-300',
                                )}
                                onClick={() => {
                                    setBulkMode((prev) => !prev);
                                    setSelectedIds([]);
                                }}
                                title="Selección múltiple para acciones en lote"
                                aria-label="Selección múltiple para acciones en lote"
                            >
                                <ListChecks className="size-4" />
                            </Button>
                        )}
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            className="h-8 gap-1.5 px-2.5 text-xs font-medium"
                            onClick={onOpenNewChat}
                        >
                            <MessageSquarePlus className="size-3.5" />
                            Nuevo
                        </Button>
                    </div>
                </div>

                {/* Buscador + Botón de Filtros en Popover */}
                <div className="flex items-center gap-2">
                    <div className="relative flex-1">
                        <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            value={search}
                            onChange={(e) => onSearchChange(e.target.value)}
                            placeholder="Buscar chat o teléfono..."
                            className="h-9 pr-8 pl-8.5 text-xs"
                        />
                        {search && (
                            <button
                                type="button"
                                onClick={() => onSearchChange('')}
                                className="absolute top-1/2 right-2 -translate-y-1/2 rounded p-0.5 text-muted-foreground hover:text-foreground"
                                aria-label="Limpiar búsqueda"
                            >
                                <X className="size-3.5" />
                            </button>
                        )}
                    </div>

                    <Popover>
                        <PopoverTrigger asChild>
                            <Button
                                type="button"
                                variant={activeFiltersCount > 0 ? 'secondary' : 'outline'}
                                size="icon"
                                className={cn(
                                    'relative h-9 w-9 shrink-0',
                                    activeFiltersCount > 0 && 'border-emerald-500/40 bg-emerald-500/10 text-emerald-600 dark:text-emerald-400',
                                )}
                                title="Filtrar por etiqueta o sucursal"
                            >
                                <SlidersHorizontal className="size-4" />
                                {activeFiltersCount > 0 && (
                                    <span className="absolute -top-1 -right-1 flex size-4 items-center justify-center rounded-full bg-emerald-500 text-[10px] font-bold text-white">
                                        {activeFiltersCount}
                                    </span>
                                )}
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent align="end" className="w-72 space-y-4 p-4">
                            <div className="flex items-center justify-between">
                                <p className="text-xs font-semibold">Filtrar conversaciones</p>
                                {activeFiltersCount > 0 && (
                                    <button
                                        type="button"
                                        onClick={clearFilters}
                                        className="text-[11px] font-medium text-primary hover:underline"
                                    >
                                        Limpiar todo
                                    </button>
                                )}
                            </div>

                            <div className="space-y-1.5">
                                <Label className="text-xs text-muted-foreground">Etiqueta</Label>
                                <Select value={tagId || 'all'} onValueChange={(v) => onTagIdChange(v === 'all' ? '' : v)}>
                                    <SelectTrigger className="h-9 text-xs">
                                        <SelectValue placeholder="Todas las etiquetas" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">Todas las etiquetas</SelectItem>
                                        {tags.map((tag) => (
                                            <SelectItem key={tag.id} value={String(tag.id)}>
                                                <span className="flex items-center gap-2">
                                                    <span
                                                        className="size-2 rounded-full"
                                                        style={{ backgroundColor: tag.color || '#3b82f6' }}
                                                    />
                                                    {tag.name}
                                                </span>
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-1.5">
                                <Label className="text-xs text-muted-foreground">Sucursal</Label>
                                <Select
                                    value={sucursalId || 'all'}
                                    onValueChange={(v) => onSucursalIdChange(v === 'all' ? '' : v)}
                                >
                                    <SelectTrigger className="h-9 text-xs">
                                        <SelectValue placeholder="Todas las sucursales" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">Todas las sucursales</SelectItem>
                                        {sucursales.map((suc) => (
                                            <SelectItem key={suc.id} value={String(suc.id)}>
                                                {suc.nombre}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        </PopoverContent>
                    </Popover>
                </div>

                {/* Chips de filtros activos */}
                {activeFiltersCount > 0 && (
                    <div className="flex flex-wrap items-center gap-1.5">
                        {activeTag && (
                            <span className="inline-flex items-center gap-1.5 rounded-full border bg-muted/60 px-2 py-0.5 text-[11px] font-medium">
                                <span
                                    className="size-2 rounded-full"
                                    style={{ backgroundColor: activeTag.color || '#3b82f6' }}
                                />
                                {activeTag.name}
                                <button
                                    type="button"
                                    onClick={() => onTagIdChange('')}
                                    className="text-muted-foreground hover:text-foreground"
                                    aria-label="Quitar filtro de etiqueta"
                                >
                                    <X className="size-3" />
                                </button>
                            </span>
                        )}
                        {activeSucursal && (
                            <span className="inline-flex items-center gap-1.5 rounded-full border bg-muted/60 px-2 py-0.5 text-[11px] font-medium">
                                {activeSucursal.nombre}
                                <button
                                    type="button"
                                    onClick={() => onSucursalIdChange('')}
                                    className="text-muted-foreground hover:text-foreground"
                                    aria-label="Quitar filtro de sucursal"
                                >
                                    <X className="size-3" />
                                </button>
                            </span>
                        )}
                    </div>
                )}
            </div>

            <div className="flex w-full flex-wrap items-center gap-x-1 border-b px-2">
                {tabs.map((t) => {
                    const isActive = tab === t.key;

                    return (
                        <button
                            key={t.key}
                            type="button"
                            onClick={() => onTabChange(t.key)}
                            className={cn(
                                'relative flex shrink-0 items-center justify-center gap-1 border-b-2 px-1.5 py-2 text-[11px] whitespace-nowrap transition-colors',
                                isActive
                                    ? 'border-emerald-500 font-semibold text-foreground'
                                    : 'border-transparent text-muted-foreground hover:text-foreground',
                            )}
                        >
                            <span>{t.label}</span>
                            <span
                                className={cn(
                                    'rounded-full px-1 py-0 text-[10px] leading-4 tabular-nums',
                                    isActive
                                        ? 'bg-emerald-500/15 font-semibold text-emerald-700 dark:text-emerald-300'
                                        : 'bg-muted text-muted-foreground',
                                )}
                            >
                                {t.count > 99 ? '99+' : t.count}
                            </span>
                        </button>
                    );
                })}
            </div>

            {/* Barra de selección múltiple activa */}
            {bulkMode && (
                <div className="flex items-center justify-between gap-2 border-b bg-emerald-500/[0.06] px-3.5 py-2 text-xs">
                    <span className="font-medium text-foreground">
                        {selectedIds.length === 0
                            ? 'Marca chats para actuar en lote'
                            : `${selectedIds.length} seleccionado${selectedIds.length === 1 ? '' : 's'}`}
                    </span>
                    <div className="flex items-center gap-2">
                        {conversations.length > 0 && (
                            <button
                                type="button"
                                className="font-medium text-emerald-700 hover:underline dark:text-emerald-300"
                                onClick={() =>
                                    setSelectedIds(
                                        selectedIds.length === conversations.length
                                            ? []
                                            : conversations.map((c) => c.id),
                                    )
                                }
                            >
                                {selectedIds.length === conversations.length ? 'Ninguno' : 'Todos'}
                            </button>
                        )}
                        <button
                            type="button"
                            className="text-muted-foreground hover:text-foreground"
                            onClick={() => {
                                setBulkMode(false);
                                setSelectedIds([]);
                            }}
                        >
                            Cerrar
                        </button>
                    </div>
                </div>
            )}

            {/* Lista de conversaciones */}
            <div className="custom-scrollbar min-h-0 flex-1 overflow-y-auto divide-y divide-border/50">
                {loading && conversations.length === 0 ? (
                    <div className="space-y-3 p-3.5">
                        {Array.from({ length: 6 }).map((_, idx) => (
                            <div key={idx} className="flex items-center gap-3 py-1">
                                <div className="size-10 shrink-0 animate-pulse rounded-full bg-muted" />
                                <div className="flex-1 space-y-2">
                                    <div className="flex justify-between gap-4">
                                        <div className="h-3.5 w-28 animate-pulse rounded bg-muted" />
                                        <div className="h-3 w-10 animate-pulse rounded bg-muted" />
                                    </div>
                                    <div className="h-3 w-44 animate-pulse rounded bg-muted/80" />
                                </div>
                            </div>
                        ))}
                    </div>
                ) : conversations.length === 0 ? (
                    <div className="flex flex-col items-center justify-center gap-2.5 px-6 py-14 text-center">
                        <div className="flex size-11 items-center justify-center rounded-full bg-muted/70 text-muted-foreground">
                            <Inbox className="size-5" />
                        </div>
                        <div className="space-y-1">
                            <p className="text-sm font-medium text-foreground">Sin conversaciones</p>
                            <p className="text-xs text-muted-foreground">
                                {search || activeFiltersCount > 0
                                    ? 'No hay chats que coincidan con tu búsqueda o filtros.'
                                    : 'Aún no hay conversaciones en esta bandeja.'}
                            </p>
                        </div>
                        {(search || activeFiltersCount > 0) && (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                className="mt-1 h-8 text-xs"
                                onClick={() => {
                                    onSearchChange('');
                                    clearFilters();
                                }}
                            >
                                Limpiar filtros
                            </Button>
                        )}
                    </div>
                ) : (
                    conversations.map((conv) => {
                        const isSelected = conv.id === selectedId;
                        const isChecked = selectedIds.includes(conv.id);
                        const contactTitle = conv.contact?.name || formatPhoneDisplay(conv.contact?.phone) || 'Sin nombre';
                        const rawPreview = conv.last_message_preview || '';
                        const cleanPreview =
                            rawPreview && rawPreview !== '[Mensaje]'
                                ? stripWhatsAppMarkdown(rawPreview)
                                : formatPhoneDisplay(conv.contact?.phone);
                        const avatarSeed = String(conv.contact?.phone || conv.contact?.name || conv.id);
                        const sla = getSlaState(conv, slaConfig, nowMs);
                        const workflowStatus = conv.workflow_status ?? 'new';
                        const workflowStatusLabel = {
                            new: 'Nuevo',
                            in_progress: 'En atención',
                            waiting_customer: 'Esperando cliente',
                            waiting_internal: 'Esperando internamente',
                            resolved: 'Resuelto',
                        }[workflowStatus];
                        const hasMeta = Boolean(
                            sla.level !== 'ok' ||
                                conv.bot_paused ||
                                conv.assigned_user ||
                                conv.tags?.length ||
                                workflowStatus !== 'in_progress',
                        );

                        return (
                            <button
                                key={conv.id}
                                type="button"
                                onClick={() => {
                                    if (bulkMode) {
                                        toggleBulkSelection(conv.id);
                                    } else {
                                        onSelect(conv);
                                    }
                                }}
                                className={cn(
                                    'relative flex w-full items-start gap-3 px-3.5 py-3 text-left transition-colors hover:bg-muted/45',
                                    isSelected && 'bg-emerald-500/[0.08] hover:bg-emerald-500/[0.08]',
                                    bulkMode && isChecked && 'bg-emerald-500/12',
                                    !isSelected &&
                                        !isChecked &&
                                        sla.level === 'critical' &&
                                        'bg-rose-500/[0.045] hover:bg-rose-500/[0.08]',
                                    !isSelected &&
                                        !isChecked &&
                                        sla.level === 'warning' &&
                                        'bg-amber-500/[0.03] hover:bg-amber-500/[0.06]',
                                )}
                            >
                                {isSelected ? (
                                    <span className="absolute top-2 bottom-2 left-0 w-1 rounded-r-full bg-emerald-500" />
                                ) : sla.level === 'critical' ? (
                                    <span className="absolute top-2 bottom-2 left-0 w-1 rounded-r-full bg-rose-500" />
                                ) : sla.level === 'warning' ? (
                                    <span className="absolute top-2 bottom-2 left-0 w-1 rounded-r-full bg-amber-500/80" />
                                ) : null}

                                {bulkMode && (
                                    <span
                                        className="pt-2.5"
                                        onClick={(e) => e.stopPropagation()}
                                    >
                                        <Checkbox
                                            checked={isChecked}
                                            onCheckedChange={() => toggleBulkSelection(conv.id)}
                                            aria-label={`Seleccionar ${contactTitle}`}
                                        />
                                    </span>
                                )}

                                {/* Avatar circular */}
                                <div className="relative shrink-0 pt-0.5">
                                    <div
                                        className={cn(
                                            'flex size-10 items-center justify-center rounded-full text-xs font-semibold ring-1',
                                            getAvatarClasses(avatarSeed),
                                        )}
                                    >
                                        {getInitials(conv.contact?.name, conv.contact?.phone)}
                                    </div>
                                    {conv.bot_paused && (
                                        <span
                                            className="absolute -right-0.5 -bottom-0.5 size-3 rounded-full bg-amber-500 ring-2 ring-card"
                                            title="Requiere atención humana (bot pausado)"
                                        />
                                    )}
                                </div>

                                <div className="min-w-0 flex-1 space-y-1">
                                    <div className="flex items-center justify-between gap-2">
                                        <span
                                            className={cn(
                                                'truncate text-sm',
                                                conv.unread_count > 0 ? 'font-semibold text-foreground' : 'font-medium text-foreground/95',
                                            )}
                                        >
                                            {contactTitle}
                                        </span>
                                        <span
                                            className={cn(
                                                'shrink-0 text-[11px] tabular-nums',
                                                conv.unread_count > 0
                                                    ? 'font-semibold text-emerald-600 dark:text-emerald-400'
                                                    : 'text-muted-foreground',
                                            )}
                                        >
                                            {formatShortTime(conv.last_message_at)}
                                        </span>
                                    </div>

                                    <div className="flex items-center justify-between gap-2">
                                        <p
                                            className={cn(
                                                'truncate text-xs',
                                                conv.unread_count > 0
                                                    ? 'font-medium text-foreground/90'
                                                    : 'text-muted-foreground',
                                            )}
                                        >
                                            {cleanPreview || 'Sin mensajes'}
                                        </p>
                                        {conv.unread_count > 0 && (
                                            <span className="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-emerald-500 px-1.5 text-[11px] font-semibold text-white tabular-nums">
                                                {conv.unread_count}
                                            </span>
                                        )}
                                    </div>

                                    {hasMeta && (
                                        <div className="flex flex-wrap items-center gap-1.5 pt-0.5">
                                            {workflowStatus !== 'in_progress' && (
                                                <span className={cn(
                                                    'inline-flex items-center rounded-md px-1.5 py-0.5 text-[10px] font-medium',
                                                    workflowStatus === 'resolved' ? 'bg-muted text-muted-foreground' :
                                                        workflowStatus === 'waiting_customer' ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300' :
                                                            workflowStatus === 'waiting_internal' ? 'bg-violet-500/15 text-violet-700 dark:text-violet-300' :
                                                                'bg-sky-500/15 text-sky-700 dark:text-sky-300',
                                                )}>
                                                    {workflowStatusLabel}
                                                </span>
                                            )}
                                            {sla.level !== 'ok' && (
                                                <span
                                                    className={cn(
                                                        'inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[10px] font-semibold tabular-nums',
                                                        sla.level === 'critical'
                                                            ? 'bg-rose-500/15 text-rose-700 dark:text-rose-300'
                                                            : 'bg-amber-500/15 text-amber-700 dark:text-amber-300',
                                                    )}
                                                    title={`Esperando respuesta hace ${formatMinutesShort(sla.minutes)}`}
                                                >
                                                    <Clock className="size-2.5 shrink-0" />
                                                    {formatMinutesShort(sla.minutes)}
                                                </span>
                                            )}
                                            {conv.bot_paused && (
                                                <span className="inline-flex items-center rounded-md bg-amber-500/15 px-1.5 py-0.5 text-[10px] font-medium text-amber-700 dark:text-amber-300">
                                                    Asesor
                                                </span>
                                            )}
                                            {conv.assigned_user && (
                                                <span
                                                    className="inline-flex items-center gap-1 rounded-md bg-muted px-1.5 py-0.5 text-[10px] text-muted-foreground"
                                                    title={conv.assigned_user.name}
                                                >
                                                    <User className="size-2.5 shrink-0" />
                                                    {getFirstName(conv.assigned_user.name)}
                                                </span>
                                            )}
                                            {conv.tags?.slice(0, 2).map((tag) => (
                                                <span
                                                    key={tag.id}
                                                    className="inline-flex items-center gap-1 rounded-md border border-border/70 bg-background/70 px-1.5 py-0.5 text-[10px] font-medium text-foreground/85"
                                                >
                                                    <span
                                                        className="size-1.5 shrink-0 rounded-full"
                                                        style={{ backgroundColor: tag.color || '#3b82f6' }}
                                                    />
                                                    <span className="max-w-[90px] truncate">{tag.name}</span>
                                                </span>
                                            ))}
                                            {(conv.tags?.length ?? 0) > 2 && (
                                                <span className="text-[10px] text-muted-foreground">
                                                    +{(conv.tags?.length ?? 0) - 2}
                                                </span>
                                            )}
                                        </div>
                                    )}
                                </div>
                            </button>
                        );
                    })
                )}
                {hasMore && (
                    <div className="border-t px-3 py-3">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            className="h-8 w-full text-xs"
                            disabled={loadingMore}
                            onClick={onLoadMore}
                        >
                            {loadingMore ? 'Cargando...' : 'Cargar más conversaciones'}
                        </Button>
                    </div>
                )}
            </div>

            {/* Barra de acciones en lote cuando hay chats marcados */}
            {bulkMode && selectedIds.length > 0 && (
                <div className="flex flex-wrap items-center justify-between gap-2 border-t bg-card px-3 py-2.5 shadow-sm">
                    <Popover>
                        <PopoverTrigger asChild>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={bulkBusy}
                                className="h-8 gap-1.5 px-2.5 text-xs"
                            >
                                <UserPlus className="size-3.5" />
                                Reasignar
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent align="start" className="w-56 space-y-1 p-1.5">
                            <button
                                type="button"
                                className="flex w-full items-center rounded-md px-2.5 py-1.5 text-left text-xs hover:bg-muted"
                                onClick={() =>
                                    runBulkAction({ action: 'assign', assigned_user_id: null })
                                }
                            >
                                Sin asignar (liberar)
                            </button>
                            {agents.map((ag) => (
                                <button
                                    key={ag.id}
                                    type="button"
                                    className="flex w-full items-center justify-between rounded-md px-2.5 py-1.5 text-left text-xs hover:bg-muted"
                                    onClick={() =>
                                        runBulkAction({
                                            action: 'assign',
                                            assigned_user_id: ag.id,
                                        })
                                    }
                                >
                                    <span className="truncate">{ag.name}</span>
                                </button>
                            ))}
                        </PopoverContent>
                    </Popover>

                    <Popover>
                        <PopoverTrigger asChild>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={bulkBusy || tags.length === 0}
                                className="h-8 gap-1.5 px-2.5 text-xs"
                            >
                                <TagIcon className="size-3.5" />
                                Etiquetar
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent align="center" className="w-60 space-y-1 p-2">
                            <p className="px-1.5 pb-1 text-[11px] font-semibold text-muted-foreground">
                                Añadir etiqueta en lote
                            </p>
                            {tags.map((tag) => (
                                <button
                                    key={tag.id}
                                    type="button"
                                    className="flex w-full items-center justify-between rounded-md px-2 py-1.5 text-xs hover:bg-muted"
                                    onClick={() =>
                                        runBulkAction({ action: 'add_tag', tag_id: tag.id })
                                    }
                                >
                                    <span className="flex items-center gap-2">
                                        <span
                                            className="size-2.5 rounded-full"
                                            style={{ backgroundColor: tag.color }}
                                        />
                                        {tag.name}
                                    </span>
                                    <Check className="size-3 text-muted-foreground" />
                                </button>
                            ))}
                        </PopoverContent>
                    </Popover>

                    <Button
                        type="button"
                        size="sm"
                        disabled={bulkBusy}
                        className="h-8 gap-1.5 bg-emerald-600 px-3 text-xs font-medium text-white hover:bg-emerald-700"
                        onClick={() => runBulkAction({ action: 'status', status: 'resolved' })}
                    >
                        <CheckCircle2 className="size-3.5" />
                        Resolver ({selectedIds.length})
                    </Button>
                </div>
            )}
        </div>
    );
}
