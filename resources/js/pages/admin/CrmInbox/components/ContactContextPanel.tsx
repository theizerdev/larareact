import { Link } from '@inertiajs/react';
import {
    Check,
    CheckCircle2,
    ClipboardList,
    Copy,
    CornerDownLeft,
    ExternalLink,
    FileText,
    History,
    Loader2,
    Plus,
    ReceiptText,
    Save,
    Send,
    ShoppingBag,
    Sliders,
    Tag as TagIcon,
    Trash2,
    User,
    UserCheck,
    UserPlus,
    Wallet,
    Wrench,
    X,
    Zap,
} from 'lucide-react';
import React, { useEffect, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import type {
    CrmContact,
    CrmAgent,
    CrmQuickReply,
    CrmTag,
    CrmBotDraft,
    FixSaleContextData,
    FixSaleOrdenReparacionContext,
} from '../types';
import { formatPhoneDisplay, getAvatarClasses, getInitials } from '../utils';

interface ContactContextPanelProps {
    contact: CrmContact | null;
    conversationId?: number | null;
    sucursalId?: number | null;
    inboundPhotosCount?: number;
    fixSaleContext: FixSaleContextData | null;
    loadingContext: boolean;
    currencySymbol?: string;
    tags: CrmTag[];
    agents: CrmAgent[];
    quickReplies: CrmQuickReply[];
    onSaveContact: (payload: {
        name: string;
        email: string;
        notes: string;
        external_ref: string;
        pipeline_stage: NonNullable<CrmContact['pipeline_stage']>;
        pipeline_lost_reason: string;
    }) => Promise<void>;
    onPromoteToClient: () => Promise<void>;
    onInsertDraft: (text: string) => void;
    onSendDocument?: (type: 'repair_order' | 'sale', recordId: number) => Promise<void>;
    onCreateTag: (name: string, color: string) => Promise<void>;
    onDeleteTag?: (id: number) => Promise<void>;
    onCreateQuickReply: (shortcut: string, title: string, body: string) => Promise<void>;
    onDeleteQuickReply: (id: number) => Promise<void>;
    onOpenConversation: (id: number) => Promise<void>;
    onRefreshContext: () => Promise<void>;
}

type ContextTab = 'fixsale' | 'history' | 'profile' | 'tasks' | 'tools';

interface ConversationTask {
    id: number;
    title: string;
    status: 'open' | 'completed';
    due_at: string | null;
    assigned_user_id: number | null;
    assigned_user: { id: number; name: string } | null;
    is_overdue: boolean;
}

const TAG_SWATCHES = [
    '#10b981',
    '#0ea5e9',
    '#3b82f6',
    '#6366f1',
    '#8b5cf6',
    '#f59e0b',
    '#ef4444',
    '#64748b',
];

export default function ContactContextPanel({
    contact,
    conversationId = null,
    sucursalId = null,
    inboundPhotosCount = 0,
    fixSaleContext,
    loadingContext,
    currencySymbol = '$',
    tags,
    agents,
    quickReplies,
    onSaveContact,
    onPromoteToClient,
    onInsertDraft,
    onSendDocument,
    onCreateTag,
    onDeleteTag,
    onCreateQuickReply,
    onDeleteQuickReply,
    onOpenConversation,
    onRefreshContext,
}: ContactContextPanelProps) {
    const [activeTab, setActiveTab] = useState<ContextTab>('fixsale');
    const [name, setName] = useState(contact?.name ?? '');
    const [email, setEmail] = useState(contact?.email ?? '');
    const [notes, setNotes] = useState(contact?.notes ?? '');
    const [externalRef, setExternalRef] = useState(contact?.external_ref ?? '');
    const [pipelineStage, setPipelineStage] = useState<NonNullable<CrmContact['pipeline_stage']>>(contact?.pipeline_stage ?? 'lead');
    const [pipelineLostReason, setPipelineLostReason] = useState(contact?.pipeline_lost_reason ?? '');
    const [saving, setSaving] = useState(false);
    const [promoting, setPromoting] = useState(false);
    const [sendingDocKey, setSendingDocKey] = useState<string | null>(null);
    const [copiedPhone, setCopiedPhone] = useState(false);
    const [tasks, setTasks] = useState<ConversationTask[]>([]);
    const [taskTitle, setTaskTitle] = useState('');
    const [taskDueAt, setTaskDueAt] = useState('');
    const [taskAssignee, setTaskAssignee] = useState('');
    const [taskError, setTaskError] = useState<string | null>(null);
    const [taskBusy, setTaskBusy] = useState(false);
    const [draftBusyId, setDraftBusyId] = useState<number | null>(null);
    const [draftError, setDraftError] = useState<string | null>(null);

    const [newTagName, setNewTagName] = useState('');
    const [newTagColor, setNewTagColor] = useState(TAG_SWATCHES[0]);
    const [creatingTag, setCreatingTag] = useState(false);

    const [qrShortcut, setQrShortcut] = useState('');
    const [qrTitle, setQrTitle] = useState('');
    const [qrBody, setQrBody] = useState('');
    const [creatingQr, setCreatingQr] = useState(false);

    const contactSignature = `${contact?.id ?? ''}|${contact?.name ?? ''}|${contact?.email ?? ''}|${contact?.notes ?? ''}|${contact?.external_ref ?? ''}|${contact?.pipeline_stage ?? ''}|${contact?.pipeline_lost_reason ?? ''}`;
    const [syncedSignature, setSyncedSignature] = useState(contactSignature);

    if (contactSignature !== syncedSignature) {
        setSyncedSignature(contactSignature);
        setName(contact?.name ?? '');
        setEmail(contact?.email ?? '');
        setNotes(contact?.notes ?? '');
        setExternalRef(contact?.external_ref ?? '');
        setPipelineStage(contact?.pipeline_stage ?? 'lead');
        setPipelineLostReason(contact?.pipeline_lost_reason ?? '');
        setCopiedPhone(false);
    }

    useEffect(() => {
        if (!conversationId) {
            return;
        }

        let cancelled = false;

        fetch(`/admin/crm-inbox/api/conversations/${conversationId}/tasks`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        })
            .then(async (response) => {
                const result = await response.json();
                if (!response.ok) {
                    throw new Error(result.message || 'No se pudieron cargar las tareas.');
                }
                if (!cancelled) {
                    setTaskError(null);
                    setTasks(result.tasks ?? []);
                }
            })
            .catch((error: unknown) => {
                if (!cancelled) {
                    setTaskError(error instanceof Error ? error.message : 'No se pudieron cargar las tareas.');
                }
            });

        return () => {
            cancelled = true;
        };
    }, [conversationId]);

    if (!contact) {
        return (
            <div className="flex h-full flex-col items-center justify-center gap-3 bg-card p-6 text-center">
                <div className="flex size-11 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                    <User className="size-5" />
                </div>
                <div className="max-w-[230px] space-y-1">
                    <p className="text-sm font-medium text-foreground">Contexto CRM y FixSale</p>
                    <p className="text-xs leading-relaxed text-muted-foreground">
                        Al elegir un chat verás aquí la ficha del cliente, sus órdenes de reparación, ventas POS y herramientas.
                    </p>
                </div>
            </div>
        );
    }

    const isProfileDirty =
        name !== (contact.name ?? '') ||
        email !== (contact.email ?? '') ||
        notes !== (contact.notes ?? '') ||
        externalRef !== (contact.external_ref ?? '');
    const isPipelineDirty =
        pipelineStage !== (contact.pipeline_stage ?? 'lead') ||
        pipelineLostReason !== (contact.pipeline_lost_reason ?? '');

    const hasPreQuote =
        Boolean(contact.custom_fields?.cotizacion_dispositivo) ||
        Boolean(contact.custom_fields?.cotizacion_falla);

    const createOrderHref = `/admin/reparaciones/create?crm_contact_id=${contact.id}${
        conversationId ? `&crm_conversation_id=${conversationId}` : ''
    }${fixSaleContext?.cliente?.id ? `&cliente_id=${fixSaleContext.cliente.id}` : ''}${
        sucursalId ? `&sucursal_id=${sucursalId}` : ''
    }`;

    const handleCopyPhone = () => {
        navigator.clipboard?.writeText(contact.phone);
        setCopiedPhone(true);
        window.setTimeout(() => setCopiedPhone(false), 1800);
    };

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        setSaving(true);

        try {
            await onSaveContact({
                name,
                email,
                notes,
                external_ref: externalRef,
                pipeline_stage: pipelineStage,
                pipeline_lost_reason: pipelineLostReason,
            });
        } finally {
            setSaving(false);
        }
    };

    const handleCreateTask = async (event: React.FormEvent) => {
        event.preventDefault();

        if (!conversationId || !taskTitle.trim()) {
            return;
        }

        setTaskBusy(true);

        setTaskError(null);
        try {
            const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
            const response = await fetch(`/admin/crm-inbox/api/conversations/${conversationId}/tasks`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    title: taskTitle.trim(),
                    due_at: taskDueAt ? new Date(taskDueAt).toISOString() : null,
                    assigned_user_id: taskAssignee ? Number(taskAssignee) : null,
                }),
            });
            const result = await response.json();
            if (!response.ok) {
                throw new Error(result.message || 'No se pudo crear la tarea.');
            }

            setTasks((current) => [result.task, ...current]);
            setTaskTitle('');
            setTaskDueAt('');
            setTaskAssignee('');
        } catch (error) {
            setTaskError(error instanceof Error ? error.message : 'No se pudo crear la tarea.');
        } finally {
            setTaskBusy(false);
        }
    };

    const toggleTask = async (task: ConversationTask) => {
        setTaskBusy(true);

        setTaskError(null);
        try {
            const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
            const response = await fetch(`/admin/crm-inbox/api/tasks/${task.id}`, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                },
                credentials: 'same-origin',
                body: JSON.stringify({ status: task.status === 'open' ? 'completed' : 'open' }),
            });
            const result = await response.json();
            if (!response.ok) {
                throw new Error(result.message || 'No se pudo actualizar la tarea.');
            }

            setTasks((current) => current.map((item) => item.id === task.id ? result.task : item));
        } catch (error) {
            setTaskError(error instanceof Error ? error.message : 'No se pudo actualizar la tarea.');
        } finally {
            setTaskBusy(false);
        }
    };

    const handlePromote = async () => {
        setPromoting(true);

        try {
            await onPromoteToClient();
        } finally {
            setPromoting(false);
        }
    };

    const handleSendTracking = (orden: FixSaleOrdenReparacionContext) => {
        const draft = `Hola ${contact.name || ''}, aquí tienes el seguimiento actualizado de tu orden #${orden.numero_orden} (${orden.dispositivo || 'Equipo'} · Estado: ${orden.estado_label}): ${orden.tracking_url}`;

        onInsertDraft(draft.replace(/\s+/g, ' ').trim());
    };

    const handleTriggerPdf = async (type: 'repair_order' | 'sale', recordId: number) => {
        if (!onSendDocument || sendingDocKey !== null) {
            return;
        }

        const key = `${type}-${recordId}`;
        setSendingDocKey(key);

        try {
            await onSendDocument(type, recordId);
        } finally {
            setSendingDocKey(null);
        }
    };

    const pendingRepairOrders = (fixSaleContext?.ordenes_reparacion ?? []).filter(
        (o) => o.saldo_restante > 0,
    );
    const pendingCreditSales = (fixSaleContext?.ventas_recientes ?? []).filter(
        (s) => s.es_credito && s.saldo_credito > 0,
    );
    const itemizedPendingTotal =
        pendingRepairOrders.reduce((acc, o) => acc + o.saldo_restante, 0) +
        pendingCreditSales.reduce((acc, s) => acc + s.saldo_credito, 0);
    const effectivePendingTotal = Math.max(
        itemizedPendingTotal,
        fixSaleContext?.cliente?.saldo_pendiente ?? 0,
    );

    const handleInsertAccountStatement = () => {
        const clienteLabel = fixSaleContext?.cliente?.nombre || contact.name || 'cliente';
        const lines: string[] = [
            `Hola *${clienteLabel}* 👋 Te compartimos tu *estado de cuenta actualizado*:`,
            '',
        ];

        pendingRepairOrders.forEach((o) => {
            lines.push(
                `• 🔧 Orden *#${o.numero_orden}* (${o.dispositivo || 'Reparación'}): *${currencySymbol}${o.saldo_restante.toFixed(2)}*`,
            );
        });

        pendingCreditSales.forEach((s) => {
            lines.push(
                `• 🧾 Ticket *${s.codigo_ticket}*${s.fecha ? ` (${s.fecha})` : ''}: *${currencySymbol}${s.saldo_credito.toFixed(2)}*`,
            );
        });

        if (pendingRepairOrders.length === 0 && pendingCreditSales.length === 0) {
            lines.push(
                `• Saldo pendiente registrado en cuenta: *${currencySymbol}${effectivePendingTotal.toFixed(2)}*`,
            );
        }

        lines.push('');
        lines.push(`💰 *Total pendiente:* *${currencySymbol}${effectivePendingTotal.toFixed(2)}*`);
        lines.push(
            'Si ya realizaste tu pago o necesitas los datos para abonarlo, respóndenos por este chat.',
        );

        onInsertDraft(lines.join('\n'));
    };

    const handleAddTag = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!newTagName.trim()) {
            return;
        }

        setCreatingTag(true);

        try {
            await onCreateTag(newTagName.trim(), newTagColor);
            setNewTagName('');
        } finally {
            setCreatingTag(false);
        }
    };

    const handleAddQuickReply = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!qrShortcut.trim() || !qrTitle.trim() || !qrBody.trim()) {
            return;
        }

        setCreatingQr(true);

        try {
            await onCreateQuickReply(qrShortcut.trim(), qrTitle.trim(), qrBody.trim());
            setQrShortcut('');
            setQrTitle('');
            setQrBody('');
        } finally {
            setCreatingQr(false);
        }
    };

    const handleBotDraftStatus = async (draft: CrmBotDraft, status: 'draft' | 'attended' | 'no_show' | 'cancelled') => {
        setDraftBusyId(draft.id);
        setDraftError(null);

        try {
            const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content ?? '';
            const response = await fetch(`/admin/crm-inbox/api/bot-drafts/${draft.id}/status`, {
                method: 'PATCH',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                },
                body: JSON.stringify({ status }),
            });
            const result = await response.json();

            if (!response.ok) {
                throw new Error(result.message || 'No se pudo actualizar el borrador.');
            }

            await onRefreshContext();
        } catch (error) {
            setDraftError(error instanceof Error ? error.message : 'No se pudo actualizar el borrador.');
        } finally {
            setDraftBusyId(null);
        }
    };

    const avatarSeed = String(contact.phone || contact.name || contact.id);

    const tabs: { key: ContextTab; label: string; icon: React.ElementType; count?: number }[] = [
        {
            key: 'fixsale',
            label: 'FixSale',
            icon: Wrench,
            count: fixSaleContext?.ordenes_reparacion?.length || undefined,
        },
        { key: 'profile', label: 'Perfil', icon: User },
        { key: 'history', label: 'Historial', icon: History, count: fixSaleContext?.conversation_history?.length || undefined },
        { key: 'tasks', label: 'Tareas', icon: ClipboardList, count: tasks.filter((task) => task.status === 'open').length || undefined },
        { key: 'tools', label: 'Herramientas', icon: Sliders },
    ];

    return (
        <div className="flex h-full flex-col bg-card">
            {/* Tarjeta de identidad del contacto */}
            <div className="space-y-3 border-b p-4">
                <div className="flex items-start gap-3">
                    <div
                        className={cn(
                            'flex size-11 shrink-0 items-center justify-center rounded-full text-sm font-semibold ring-1',
                            getAvatarClasses(avatarSeed),
                        )}
                    >
                        {getInitials(contact.name, contact.phone)}
                    </div>

                    <div className="min-w-0 flex-1 space-y-1">
                        <div className="flex items-center justify-between gap-2">
                            <h3 className="truncate text-sm font-semibold text-foreground">
                                {contact.name || 'Contacto sin nombre'}
                            </h3>
                            <Badge
                                variant="outline"
                                className={cn(
                                    'shrink-0 text-[10px]',
                                    fixSaleContext?.cliente
                                        ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {fixSaleContext?.cliente ? 'Cliente' : 'Prospecto'}
                            </Badge>
                        </div>

                        <div className="flex items-center gap-1.5">
                            <span className="truncate font-mono text-xs text-muted-foreground">
                                {formatPhoneDisplay(contact.phone)}
                            </span>
                            <button
                                type="button"
                                onClick={handleCopyPhone}
                                className="rounded p-1 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                title="Copiar teléfono"
                            >
                                {copiedPhone ? (
                                    <Check className="size-3 text-emerald-500" />
                                ) : (
                                    <Copy className="size-3" />
                                )}
                            </button>
                        </div>
                    </div>
                </div>

                {/* Acciones rápidas holgadas */}
                <div className="grid grid-cols-2 gap-2">
                    <Button
                        asChild
                        size="sm"
                        variant="outline"
                        className="h-8 gap-1.5 text-xs"
                        title={
                            inboundPhotosCount > 0
                                ? `Crear orden prellenada con el cliente y ${inboundPhotosCount} foto(s) enviadas por WhatsApp`
                                : 'Crear orden de reparación prellenada con los datos de este cliente'
                        }
                    >
                        <Link href={createOrderHref}>
                            <Wrench className="size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                            <span className="truncate">Pre-orden</span>
                            {inboundPhotosCount > 0 && (
                                <span className="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-emerald-500/15 px-1 text-[10px] font-semibold text-emerald-700 dark:text-emerald-300">
                                    {Math.min(4, inboundPhotosCount)}📷
                                </span>
                            )}
                        </Link>
                    </Button>
                    <Button asChild size="sm" variant="outline" className="h-8 gap-1.5 text-xs">
                        <Link href="/admin/ventas/terminal">
                            <Wallet className="size-3.5 shrink-0 text-sky-600 dark:text-sky-400" />
                            <span>Abrir POS</span>
                        </Link>
                    </Button>
                </div>
            </div>

            {/* Navegación interna del contexto CRM */}
            <div className="grid grid-cols-3 gap-x-1 border-b bg-muted/20 px-2 pt-1">
                {tabs.map((item) => {
                    const Icon = item.icon;
                    const active = activeTab === item.key;

                    return (
                        <button
                            key={item.key}
                            type="button"
                            onClick={() => setActiveTab(item.key)}
                            title={item.label}
                            className={cn(
                                'flex min-w-0 items-center justify-center gap-1 border-b-2 px-1 py-2.5 text-[11px] font-medium transition-colors',
                                active
                                    ? 'border-emerald-500 font-semibold text-foreground'
                                    : 'border-transparent text-muted-foreground hover:text-foreground',
                            )}
                        >
                            <Icon className="size-3.5 shrink-0" />
                            <span className="min-w-0 truncate whitespace-nowrap">{item.label}</span>
                            {item.count !== undefined && (
                                <span className="shrink-0 rounded-full bg-emerald-500/15 px-1.5 py-0 text-[10px] font-semibold text-emerald-700 dark:text-emerald-300">
                                    {item.count}
                                </span>
                            )}
                        </button>
                    );
                })}
            </div>

            {/* Contenido de la pestaña activa */}
            <div className="custom-scrollbar min-h-0 flex-1 overflow-y-auto p-4">
                {/* TAB 1: CONTEXTO FIXSALE */}
                {activeTab === 'fixsale' && (
                    <div className="space-y-4">
                        {loadingContext ? (
                            <div className="space-y-3 py-4">
                                <div className="h-16 animate-pulse rounded-xl bg-muted/70" />
                                <div className="h-24 animate-pulse rounded-xl bg-muted/70" />
                            </div>
                        ) : (
                            <>
                                {/* Estado de Cliente */}
                                {fixSaleContext?.cliente ? (
                                    <div className="space-y-2 rounded-xl border border-emerald-500/30 bg-emerald-500/[0.06] p-3.5">
                                        <div className="flex items-center gap-2 text-xs font-semibold text-emerald-700 dark:text-emerald-300">
                                            <UserCheck className="size-4 shrink-0" />
                                            <span className="truncate">
                                                {fixSaleContext.cliente.nombre}
                                            </span>
                                        </div>
                                        <div className="grid grid-cols-2 gap-2 pt-1 text-xs">
                                            <div className="rounded-lg bg-background/80 px-2.5 py-1.5">
                                                <p className="text-[10px] text-muted-foreground">
                                                    Saldo pendiente
                                                </p>
                                                <p className="font-semibold text-foreground tabular-nums">
                                                    {currencySymbol}
                                                    {effectivePendingTotal.toFixed(2)}
                                                </p>
                                            </div>
                                            <div className="rounded-lg bg-background/80 px-2.5 py-1.5">
                                                <p className="text-[10px] text-muted-foreground">
                                                    Límite crédito
                                                </p>
                                                <p className="font-semibold text-foreground tabular-nums">
                                                    {currencySymbol}
                                                    {fixSaleContext.cliente.limite_credito.toFixed(2)}
                                                </p>
                                            </div>
                                        </div>
                                        {effectivePendingTotal > 0 && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="mt-1 h-8 w-full gap-1.5 border-amber-500/40 bg-amber-500/10 text-xs font-medium text-amber-800 hover:bg-amber-500/20 dark:text-amber-300"
                                                onClick={handleInsertAccountStatement}
                                            >
                                                <ReceiptText className="size-3.5" />
                                                Enviar estado de cuenta ({currencySymbol}
                                                {effectivePendingTotal.toFixed(2)})
                                            </Button>
                                        )}
                                    </div>
                                ) : (
                                    <div className="space-y-2.5 rounded-xl border border-dashed p-3.5">
                                        <p className="text-xs leading-relaxed text-muted-foreground">
                                            Este número todavía no está vinculado a un cliente en FixSale.
                                        </p>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="h-9 w-full gap-1.5 text-xs font-medium"
                                            disabled={promoting}
                                            onClick={handlePromote}
                                        >
                                            {promoting ? (
                                                <Loader2 className="size-3.5 animate-spin" />
                                            ) : (
                                                <UserPlus className="size-3.5" />
                                            )}
                                            {promoting
                                                ? 'Registrando...'
                                                : 'Registrar como Cliente FixSale'}
                                        </Button>
                                        {effectivePendingTotal > 0 && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="h-8 w-full gap-1.5 border-amber-500/40 bg-amber-500/10 text-xs font-medium text-amber-800 hover:bg-amber-500/20 dark:text-amber-300"
                                                onClick={handleInsertAccountStatement}
                                            >
                                                <ReceiptText className="size-3.5" />
                                                Enviar estado de cuenta ({currencySymbol}
                                                {effectivePendingTotal.toFixed(2)})
                                            </Button>
                                        )}
                                    </div>
                                )}

                                {Boolean(fixSaleContext?.bot_drafts?.length) && (
                                    <div className="space-y-2.5">
                                        <h4 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                            Borradores del bot
                                        </h4>
                                        {fixSaleContext?.bot_drafts?.map((draft) => {
                                            const items = Array.isArray(draft.payload.items)
                                                ? draft.payload.items as Array<{ item?: Record<string, unknown>; quantity?: number }>
                                                : [];
                                            const statusLabel = {
                                                draft: 'Borrador',
                                                attended: 'Asistió',
                                                no_show: 'No asistió',
                                                cancelled: 'Cancelado',
                                                converted: 'Convertido',
                                            }[draft.status];
                                            const canOpen = draft.status === 'attended';
                                            const draftHref = draft.type === 'sale'
                                                ? `/admin/ventas/terminal?crm_bot_draft_id=${draft.id}`
                                                : `/admin/reparaciones/create?crm_contact_id=${contact.id}&crm_conversation_id=${conversationId ?? ''}&crm_bot_draft_id=${draft.id}`;

                                            return (
                                                <div key={draft.id} className="space-y-2 rounded-xl border bg-background p-3">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <span className="text-xs font-semibold text-foreground">
                                                            {draft.type === 'sale' ? 'Pre-venta' : 'Pre-orden'}
                                                        </span>
                                                        <Badge variant="outline" className="text-[10px]">
                                                            {statusLabel}
                                                        </Badge>
                                                    </div>
                                                    {draft.type === 'sale' ? (
                                                        <div className="space-y-1 text-xs text-muted-foreground">
                                                            {items.map((line, index) => (
                                                                <p key={`${String(line.item?.id ?? index)}-${index}`}>
                                                                    {String(line.item?.name ?? 'Artículo')} × {Number(line.quantity ?? 0)}
                                                                </p>
                                                            ))}
                                                            <p>
                                                                Subtotal estimado: {String(items[0]?.item?.currency ?? currencySymbol)}
                                                                {Number(draft.payload.subtotal ?? 0).toFixed(2)}
                                                            </p>
                                                            <p className="text-[10px]">Impuestos se calculan en POS.</p>
                                                        </div>
                                                    ) : (
                                                        <div className="space-y-1 text-xs">
                                                            <p><span className="font-medium">Equipo:</span> {String(draft.payload.device ?? '')}</p>
                                                            <p className="text-muted-foreground"><span className="font-medium">Solicitud:</span> {String(draft.payload.issue ?? '')}</p>
                                                        </div>
                                                    )}
                                                    {draft.status === 'no_show' && (
                                                        <p className="text-[11px] text-amber-700 dark:text-amber-300">
                                                            Se conserva el borrador; no se creó una venta u orden ni se afectó inventario.
                                                        </p>
                                                    )}
                                                    <div className="flex flex-wrap gap-1.5">
                                                        {canOpen && (
                                                            <Button asChild size="sm" className="h-7 text-[11px]">
                                                                <Link href={draftHref}>
                                                                    {draft.type === 'sale' ? 'Revisar en POS' : 'Preparar orden'}
                                                                </Link>
                                                            </Button>
                                                        )}
                                                        {draft.status === 'draft' && (
                                                            <>
                                                                <Button
                                                                    size="sm"
                                                                    variant="outline"
                                                                    className="h-7 text-[11px]"
                                                                    disabled={draftBusyId === draft.id}
                                                                    onClick={() => handleBotDraftStatus(draft, 'attended')}
                                                                >
                                                                    Confirmar asistencia
                                                                </Button>
                                                                <Button
                                                                    size="sm"
                                                                    variant="outline"
                                                                    className="h-7 text-[11px]"
                                                                    disabled={draftBusyId === draft.id}
                                                                    onClick={() => handleBotDraftStatus(draft, 'no_show')}
                                                                >
                                                                    Marcar no asistió
                                                                </Button>
                                                                <Button
                                                                    size="sm"
                                                                    variant="ghost"
                                                                    className="h-7 text-[11px]"
                                                                    disabled={draftBusyId === draft.id}
                                                                    onClick={() => handleBotDraftStatus(draft, 'cancelled')}
                                                                >
                                                                    Cancelar
                                                                </Button>
                                                            </>
                                                        )}
                                                        {draft.status === 'attended' && (
                                                            <Button
                                                                size="sm"
                                                                variant="outline"
                                                                className="h-7 text-[11px]"
                                                                disabled={draftBusyId === draft.id}
                                                                onClick={() => handleBotDraftStatus(draft, 'no_show')}
                                                            >
                                                                Marcar no asistió
                                                            </Button>
                                                        )}
                                                        {draft.status === 'no_show' && (
                                                            <Button
                                                                size="sm"
                                                                variant="outline"
                                                                className="h-7 text-[11px]"
                                                                disabled={draftBusyId === draft.id}
                                                                onClick={() => handleBotDraftStatus(draft, 'draft')}
                                                            >
                                                                Reactivar borrador
                                                            </Button>
                                                        )}
                                                    </div>
                                                </div>
                                            );
                                        })}
                                        {draftError && <p className="text-xs text-destructive">{draftError}</p>}
                                    </div>
                                )}

                                {/* Pre-cotización capturada por Bot */}
                                {hasPreQuote && (
                                    <div className="space-y-2.5 rounded-xl border border-amber-500/40 bg-amber-500/10 p-3.5">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="flex items-center gap-1.5 text-xs font-semibold text-amber-800 dark:text-amber-300">
                                                <ClipboardList className="size-4" />
                                                Solicitud de pre-orden capturada
                                            </span>
                                            <Badge
                                                variant="outline"
                                                className="border-amber-500/40 text-[10px]"
                                            >
                                                Bot
                                            </Badge>
                                        </div>
                                        <div className="space-y-1 text-xs">
                                            {Boolean(contact.custom_fields?.cotizacion_dispositivo) && (
                                                <p>
                                                    <span className="font-medium text-muted-foreground">
                                                        Equipo:{' '}
                                                    </span>
                                                    <span className="font-medium text-foreground">
                                                        {String(
                                                            contact.custom_fields
                                                                ?.cotizacion_dispositivo,
                                                        )}
                                                    </span>
                                                </p>
                                            )}
                                            {Boolean(contact.custom_fields?.cotizacion_falla) && (
                                                <p>
                                                    <span className="font-medium text-muted-foreground">
                                                        Falla:{' '}
                                                    </span>
                                                    <span className="text-foreground">
                                                        {String(
                                                            contact.custom_fields?.cotizacion_falla,
                                                        )}
                                                    </span>
                                                </p>
                                            )}
                                        </div>
                                        {contact.custom_fields?.cotizacion_estado === 'pendiente' && (
                                            <Button
                                                asChild
                                                size="sm"
                                                className="h-8 w-full gap-1.5 bg-amber-600 text-xs font-semibold text-white hover:bg-amber-700"
                                            >
                                                <Link href={createOrderHref}>
                                                    <Wrench className="size-3.5" />
                                                    Preparar orden existente
                                                </Link>
                                            </Button>
                                        )}
                                        {contact.custom_fields?.cotizacion_estado === 'borrador' && (
                                            <p className="text-[11px] text-muted-foreground">
                                                Solicitud guardada como borrador. Usa el registro de arriba para revisarla o abrir el flujo operativo cuando el cliente asista.
                                            </p>
                                        )}
                                    </div>
                                )}

                                {/* Órdenes de Reparación */}
                                <div className="space-y-2.5">
                                    <div className="flex items-center justify-between">
                                        <h4 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                            Órdenes de Reparación
                                        </h4>
                                        <span className="text-xs text-muted-foreground tabular-nums">
                                            {fixSaleContext?.ordenes_reparacion?.length ?? 0}
                                        </span>
                                    </div>

                                    {fixSaleContext?.ordenes_reparacion?.length ? (
                                        <div className="space-y-2.5">
                                            {fixSaleContext.ordenes_reparacion.map((orden) => (
                                                <div
                                                    key={orden.id}
                                                    className="space-y-2 rounded-xl border bg-background p-3 transition-colors hover:border-foreground/20"
                                                >
                                                    <div className="flex items-center justify-between gap-2">
                                                        <Link
                                                            href={orden.url}
                                                            className="flex items-center gap-1 text-xs font-semibold text-primary hover:underline"
                                                        >
                                                            #{orden.numero_orden}
                                                            <ExternalLink className="size-3" />
                                                        </Link>
                                                        <span className="text-xs font-semibold tabular-nums">
                                                            {currencySymbol}
                                                            {orden.costo_estimado.toFixed(2)}
                                                        </span>
                                                    </div>

                                                    <p className="truncate text-xs text-foreground/90">
                                                        {orden.dispositivo || 'Equipo en taller'}
                                                    </p>

                                                    {orden.saldo_restante > 0 && (
                                                        <p className="text-[11px] text-amber-600 dark:text-amber-400">
                                                            Saldo pendiente: {currencySymbol}
                                                            {orden.saldo_restante.toFixed(2)}
                                                        </p>
                                                    )}

                                                    <div className="flex flex-wrap items-center justify-between gap-1.5 pt-0.5">
                                                        <Badge
                                                            variant="secondary"
                                                            className="text-[10px]"
                                                        >
                                                            {orden.estado_label}
                                                        </Badge>
                                                        <div className="flex items-center gap-1">
                                                            {onSendDocument && (
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="outline"
                                                                    className="h-7 gap-1 px-2 text-[11px]"
                                                                    disabled={sendingDocKey !== null}
                                                                    onClick={() =>
                                                                        handleTriggerPdf(
                                                                            'repair_order',
                                                                            orden.id,
                                                                        )
                                                                    }
                                                                    title="Generar y enviar el comprobante PDF de esta orden al chat"
                                                                >
                                                                    {sendingDocKey ===
                                                                    `repair_order-${orden.id}` ? (
                                                                        <Loader2 className="size-3 animate-spin" />
                                                                    ) : (
                                                                        <FileText className="size-3" />
                                                                    )}
                                                                    PDF
                                                                </Button>
                                                            )}
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="ghost"
                                                                className="h-7 gap-1 px-2 text-[11px] text-emerald-600 hover:text-emerald-700 dark:text-emerald-400"
                                                                onClick={() =>
                                                                    handleSendTracking(orden)
                                                                }
                                                            >
                                                                <Send className="size-3" />
                                                                Tracking
                                                            </Button>
                                                        </div>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    ) : (
                                        <div className="rounded-xl border border-dashed px-4 py-6 text-center text-xs text-muted-foreground">
                                            Sin órdenes de reparación vinculadas.
                                        </div>
                                    )}
                                </div>

                                {/* Ventas POS Recientes */}
                                {Boolean(fixSaleContext?.ventas_recientes?.length) && (
                                    <div className="space-y-2.5 pt-1">
                                        <div className="flex items-center justify-between">
                                            <h4 className="flex items-center gap-1.5 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                                <ShoppingBag className="size-3.5" />
                                                Ventas POS Recientes
                                            </h4>
                                            <span className="text-xs text-muted-foreground tabular-nums">
                                                {fixSaleContext?.ventas_recientes.length}
                                            </span>
                                        </div>

                                        <div className="space-y-2">
                                            {fixSaleContext?.ventas_recientes.map((sale) => (
                                                <div
                                                    key={sale.id}
                                                    className="space-y-2 rounded-xl border bg-background px-3 py-2.5 text-xs"
                                                >
                                                    <div className="flex items-center justify-between gap-2">
                                                        <div className="min-w-0 space-y-0.5">
                                                            <p className="truncate font-semibold">
                                                                {sale.codigo_ticket}
                                                            </p>
                                                            <p className="text-[11px] text-muted-foreground">
                                                                {sale.fecha || ''} ·{' '}
                                                                {sale.metodo_pago || 'POS'}
                                                            </p>
                                                        </div>
                                                        <div className="shrink-0 text-right">
                                                            <p className="font-semibold tabular-nums">
                                                                {currencySymbol}
                                                                {sale.total.toFixed(2)}
                                                            </p>
                                                            {sale.es_credito &&
                                                                sale.saldo_credito > 0 && (
                                                                    <p className="text-[10px] text-amber-600 dark:text-amber-400">
                                                                        Debe {currencySymbol}
                                                                        {sale.saldo_credito.toFixed(
                                                                            2,
                                                                        )}
                                                                    </p>
                                                                )}
                                                        </div>
                                                    </div>
                                                    {onSendDocument && (
                                                        <div className="flex justify-end border-t border-border/50 pt-1.5">
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="outline"
                                                                className="h-7 gap-1 px-2.5 text-[11px]"
                                                                disabled={sendingDocKey !== null}
                                                                onClick={() =>
                                                                    handleTriggerPdf(
                                                                        'sale',
                                                                        sale.id,
                                                                    )
                                                                }
                                                            >
                                                                {sendingDocKey ===
                                                                `sale-${sale.id}` ? (
                                                                    <Loader2 className="size-3 animate-spin" />
                                                                ) : (
                                                                    <FileText className="size-3" />
                                                                )}
                                                                Enviar recibo PDF
                                                            </Button>
                                                        </div>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </>
                        )}
                    </div>
                )}

                {activeTab === 'history' && (
                    <div className="space-y-3">
                        <div>
                            <h4 className="text-sm font-semibold">Conversaciones anteriores</h4>
                            <p className="text-xs text-muted-foreground">Últimos chats del contacto y su resultado.</p>
                        </div>
                        {fixSaleContext?.conversation_history?.filter((item) => item.id !== conversationId).length ? (
                            fixSaleContext.conversation_history
                                .filter((item) => item.id !== conversationId)
                                .map((item) => (
                                    <div key={item.id} className="space-y-2 rounded-xl border p-3">
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <p className="text-xs font-semibold">
                                                    {item.workflow_status === 'resolved'
                                                        ? 'Resuelto'
                                                        : item.workflow_status === 'waiting_customer'
                                                          ? 'Esperando al cliente'
                                                          : item.workflow_status === 'waiting_internal'
                                                            ? 'Esperando internamente'
                                                            : item.workflow_status === 'in_progress'
                                                              ? 'En atención'
                                                              : 'Nuevo'}
                                                </p>
                                                <p className="mt-0.5 text-[11px] text-muted-foreground">
                                                    {item.last_message_at
                                                        ? new Intl.DateTimeFormat('es', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(item.last_message_at))
                                                        : 'Sin actividad registrada'}
                                                    {item.sucursal?.nombre ? ` · ${item.sucursal.nombre}` : ''}
                                                </p>
                                            </div>
                                            <Badge variant="outline" className="shrink-0 text-[10px]">
                                                {item.messages_count} mensajes
                                            </Badge>
                                        </div>
                                        {item.last_message_preview && (
                                            <p className="line-clamp-2 text-xs text-muted-foreground">{item.last_message_preview}</p>
                                        )}
                                        {item.resolution_reason && (
                                            <p className="text-[11px] text-muted-foreground">Cierre: {item.resolution_reason}</p>
                                        )}
                                        {item.assigned_user && (
                                            <p className="text-[11px] text-muted-foreground">Asesor: {item.assigned_user.name}</p>
                                        )}
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="h-7 w-full gap-1.5 text-[11px]"
                                            onClick={() => void onOpenConversation(item.id)}
                                        >
                                            <ExternalLink className="size-3" />
                                            Abrir conversación
                                        </Button>
                                    </div>
                                ))
                        ) : (
                            <div className="rounded-xl border border-dashed px-4 py-8 text-center text-xs text-muted-foreground">
                                No hay otras conversaciones registradas para este contacto.
                            </div>
                        )}
                    </div>
                )}

                {/* TAB 2: FICHA CRM */}
                {activeTab === 'profile' && (
                    <form onSubmit={handleSave} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label className="text-xs font-medium">Teléfono WhatsApp</Label>
                            <Input
                                value={formatPhoneDisplay(contact.phone)}
                                disabled
                                className="h-9 bg-muted/60 font-mono text-xs"
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label className="text-xs font-medium">Nombre completo</Label>
                            <Input
                                value={name}
                                onChange={(e) => setName(e.target.value)}
                                placeholder="Nombre del cliente"
                                className="h-9 text-sm"
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label className="text-xs font-medium">Correo electrónico</Label>
                            <Input
                                type="email"
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                placeholder="cliente@correo.com"
                                className="h-9 text-sm"
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label className="text-xs font-medium">Referencia externa</Label>
                            <Input
                                value={externalRef}
                                onChange={(e) => setExternalRef(e.target.value)}
                                placeholder="ID en otro sistema (opcional)"
                                className="h-9 text-sm"
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label className="text-xs font-medium">Notas internas CRM</Label>
                            <Textarea
                                value={notes}
                                onChange={(e) => setNotes(e.target.value)}
                                rows={4}
                                placeholder="Preferencias, historial o contexto importante del cliente..."
                                className="resize-none text-sm"
                            />
                        </div>

                        <section className="space-y-3 rounded-xl border bg-muted/20 p-3.5">
                            <div>
                                <h4 className="text-xs font-semibold">Pipeline comercial</h4>
                                <p className="mt-0.5 text-[11px] text-muted-foreground">Actualiza la etapa de esta oportunidad.</p>
                            </div>
                            <select
                                aria-label="Etapa comercial"
                                value={pipelineStage}
                                onChange={(event) => setPipelineStage(event.target.value as NonNullable<CrmContact['pipeline_stage']>)}
                                className="h-9 w-full rounded-md border bg-background px-3 text-sm"
                            >
                                <option value="lead">Prospecto</option>
                                <option value="qualified">Calificado</option>
                                <option value="proposal">Propuesta</option>
                                <option value="won">Ganado</option>
                                <option value="lost">Perdido</option>
                            </select>
                            {pipelineStage === 'lost' && (
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Motivo de pérdida</Label>
                                    <Textarea
                                        value={pipelineLostReason}
                                        onChange={(event) => setPipelineLostReason(event.target.value)}
                                        rows={2}
                                        maxLength={1000}
                                        placeholder="Indica por qué no se concretó..."
                                        className="resize-none text-sm"
                                    />
                                </div>
                            )}
                        </section>

                        <Button
                            type="submit"
                            className="h-9 w-full gap-1.5 text-xs font-medium"
                            disabled={saving || (!isProfileDirty && !isPipelineDirty) || (pipelineStage === 'lost' && !pipelineLostReason.trim())}
                        >
                            {saving ? (
                                <Loader2 className="size-3.5 animate-spin" />
                            ) : (
                                <Save className="size-3.5" />
                            )}
                            {saving ? 'Guardando...' : 'Guardar cambios'}
                        </Button>
                    </form>
                )}

                {activeTab === 'tasks' && (
                    <div className="space-y-4">
                        <div>
                            <h4 className="text-sm font-semibold">Tareas de seguimiento</h4>
                            <p className="text-xs text-muted-foreground">Asigna responsables y fechas límite para este chat.</p>
                        </div>
                        {taskError && <p role="alert" className="rounded-md bg-rose-500/10 px-3 py-2 text-xs text-rose-700">{taskError}</p>}
                        <form onSubmit={handleCreateTask} className="space-y-2.5 rounded-xl border bg-muted/20 p-3">
                            <Input
                                value={taskTitle}
                                onChange={(event) => setTaskTitle(event.target.value)}
                                maxLength={180}
                                placeholder="Ej. Enviar cotización"
                                className="h-9 text-sm"
                                required
                            />
                            <select
                                aria-label="Responsable de la tarea"
                                value={taskAssignee}
                                onChange={(event) => setTaskAssignee(event.target.value)}
                                className="h-9 w-full rounded-md border bg-background px-3 text-xs"
                            >
                                <option value="">Sin responsable</option>
                                {agents.map((agent) => <option key={agent.id} value={agent.id}>{agent.name}</option>)}
                            </select>
                            <Input
                                type="datetime-local"
                                aria-label="Fecha límite"
                                value={taskDueAt}
                                onChange={(event) => setTaskDueAt(event.target.value)}
                                className="h-9 text-xs"
                            />
                            <Button type="submit" size="sm" className="w-full gap-1.5" disabled={taskBusy || !taskTitle.trim()}>
                                {taskBusy ? <Loader2 className="size-3.5 animate-spin" /> : <Plus className="size-3.5" />}
                                Crear tarea
                            </Button>
                        </form>
                        <div className="space-y-2">
                            {tasks.length === 0 ? (
                                <div className="rounded-xl border border-dashed px-4 py-8 text-center text-xs text-muted-foreground">
                                    No hay tareas para esta conversación.
                                </div>
                            ) : tasks.map((task) => {
                                const overdue = task.is_overdue;

                                return (
                                    <div key={task.id} className="flex items-start gap-2.5 rounded-xl border p-3">
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="size-7 shrink-0"
                                            title={task.status === 'open' ? 'Marcar completada' : 'Reabrir tarea'}
                                            disabled={taskBusy}
                                            onClick={() => void toggleTask(task)}
                                        >
                                            {task.status === 'completed'
                                                ? <CheckCircle2 className="size-4 text-emerald-600" />
                                                : <span className="size-4 rounded-full border-2 border-muted-foreground/50" />}
                                        </Button>
                                        <div className="min-w-0 flex-1">
                                            <p className={cn('text-xs font-medium', task.status === 'completed' && 'text-muted-foreground line-through')}>{task.title}</p>
                                            <p className="mt-1 text-[11px] text-muted-foreground">
                                                {task.assigned_user?.name || 'Sin responsable'}
                                                {task.due_at ? ` · ${new Intl.DateTimeFormat('es', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(task.due_at))}` : ' · Sin vencimiento'}
                                            </p>
                                        </div>
                                        {overdue && <Badge variant="outline" className="border-rose-500/40 text-[10px] text-rose-700">Vencida</Badge>}
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                )}

                {/* TAB 3: HERRAMIENTAS (ETIQUETAS Y RESPUESTAS RÁPIDAS) */}
                {activeTab === 'tools' && (
                    <div className="space-y-6">
                        {/* Etiquetas */}
                        <section className="space-y-3">
                            <div className="flex items-center justify-between">
                                <h4 className="flex items-center gap-1.5 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                    <TagIcon className="size-3.5" />
                                    Etiquetas ({tags.length})
                                </h4>
                            </div>

                            {tags.length > 0 ? (
                                <div className="flex flex-wrap gap-1.5">
                                    {tags.map((t) => (
                                        <span
                                            key={t.id}
                                            className="inline-flex items-center gap-1.5 rounded-full border bg-background px-2.5 py-1 text-xs font-medium"
                                        >
                                            <span
                                                className="size-2 rounded-full"
                                                style={{ backgroundColor: t.color }}
                                            />
                                            <span>{t.name}</span>
                                            {onDeleteTag && (
                                                <button
                                                    type="button"
                                                    onClick={() => onDeleteTag(t.id)}
                                                    className="ml-0.5 text-muted-foreground hover:text-destructive"
                                                    title={`Eliminar etiqueta ${t.name}`}
                                                >
                                                    <X className="size-3" />
                                                </button>
                                            )}
                                        </span>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-xs text-muted-foreground">
                                    Aún no hay etiquetas creadas.
                                </p>
                            )}

                            <form
                                onSubmit={handleAddTag}
                                className="space-y-3 rounded-xl border bg-background p-3.5"
                            >
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Nueva etiqueta</Label>
                                    <Input
                                        value={newTagName}
                                        onChange={(e) => setNewTagName(e.target.value)}
                                        placeholder="Ej. VIP, Garantía, Urgente"
                                        className="h-9 text-xs"
                                    />
                                </div>

                                <div className="space-y-1.5">
                                    <Label className="text-xs text-muted-foreground">Color</Label>
                                    <div className="flex items-center gap-1.5">
                                        {TAG_SWATCHES.map((swatch) => (
                                            <button
                                                key={swatch}
                                                type="button"
                                                onClick={() => setNewTagColor(swatch)}
                                                className={cn(
                                                    'size-6 rounded-full transition-transform',
                                                    newTagColor === swatch &&
                                                        'scale-110 ring-2 ring-foreground ring-offset-2 ring-offset-background',
                                                )}
                                                style={{ backgroundColor: swatch }}
                                                aria-label={`Color ${swatch}`}
                                            />
                                        ))}
                                    </div>
                                </div>

                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="secondary"
                                    className="h-8 w-full gap-1.5 text-xs"
                                    disabled={creatingTag || !newTagName.trim()}
                                >
                                    {creatingTag ? (
                                        <Loader2 className="size-3.5 animate-spin" />
                                    ) : (
                                        <Plus className="size-3.5" />
                                    )}
                                    Crear etiqueta
                                </Button>
                            </form>
                        </section>

                        {/* Respuestas Rápidas */}
                        <section className="space-y-3 border-t pt-5">
                            <div className="flex items-center justify-between">
                                <h4 className="flex items-center gap-1.5 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                    <Zap className="size-3.5 text-amber-500" />
                                    Respuestas Rápidas ({quickReplies.length})
                                </h4>
                            </div>

                            {quickReplies.length > 0 && (
                                <div className="space-y-2">
                                    {quickReplies.map((qr) => (
                                        <div
                                            key={qr.id}
                                            className="flex items-start justify-between gap-2 rounded-xl border bg-background p-2.5 text-xs"
                                        >
                                            <div className="min-w-0 flex-1 space-y-0.5">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="font-mono font-semibold text-emerald-600 dark:text-emerald-400">
                                                        {qr.shortcut}
                                                    </span>
                                                    <span className="truncate font-medium">
                                                        {qr.title}
                                                    </span>
                                                </div>
                                                <p className="line-clamp-2 text-[11px] text-muted-foreground">
                                                    {qr.body}
                                                </p>
                                            </div>
                                            <div className="flex shrink-0 items-center gap-1">
                                                <Button
                                                    type="button"
                                                    size="icon"
                                                    variant="ghost"
                                                    className="size-7 text-emerald-600 dark:text-emerald-400"
                                                    title="Insertar en el chat"
                                                    onClick={() => onInsertDraft(qr.body)}
                                                >
                                                    <CornerDownLeft className="size-3.5" />
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="icon"
                                                    variant="ghost"
                                                    className="size-7 text-muted-foreground hover:text-destructive"
                                                    title="Eliminar respuesta rápida"
                                                    onClick={() => onDeleteQuickReply(qr.id)}
                                                >
                                                    <Trash2 className="size-3.5" />
                                                </Button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}

                            <form
                                onSubmit={handleAddQuickReply}
                                className="space-y-3 rounded-xl border bg-background p-3.5"
                            >
                                <p className="text-xs font-semibold">Nueva respuesta rápida</p>
                                <div className="grid grid-cols-2 gap-2">
                                    <div className="space-y-1">
                                        <Label className="text-[11px]">Atajo</Label>
                                        <Input
                                            value={qrShortcut}
                                            onChange={(e) => setQrShortcut(e.target.value)}
                                            placeholder="/horario"
                                            className="h-9 text-xs"
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label className="text-[11px]">Título</Label>
                                        <Input
                                            value={qrTitle}
                                            onChange={(e) => setQrTitle(e.target.value)}
                                            placeholder="Horario tienda"
                                            className="h-9 text-xs"
                                        />
                                    </div>
                                </div>
                                <div className="space-y-1">
                                    <Label className="text-[11px]">Mensaje</Label>
                                    <Textarea
                                        value={qrBody}
                                        onChange={(e) => setQrBody(e.target.value)}
                                        rows={3}
                                        placeholder="Hola {{nombre}}, en {{empresa}} te atendemos de..."
                                        className="resize-none text-xs"
                                    />
                                </div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="secondary"
                                    className="h-8 w-full gap-1.5 text-xs"
                                    disabled={
                                        creatingQr ||
                                        !qrShortcut.trim() ||
                                        !qrTitle.trim() ||
                                        !qrBody.trim()
                                    }
                                >
                                    {creatingQr ? (
                                        <Loader2 className="size-3.5 animate-spin" />
                                    ) : (
                                        <Plus className="size-3.5" />
                                    )}
                                    Guardar respuesta rápida
                                </Button>
                            </form>
                        </section>
                    </div>
                )}
            </div>
        </div>
    );
}
