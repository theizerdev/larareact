import { Head, Link } from '@inertiajs/react';
import {
    Bot,
    KeyRound,
    Loader2,
    MessageSquare,
    Radio,
    Smartphone,
    Wifi,
    WifiOff,
} from 'lucide-react';
import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { getEcho } from '@/lib/echo';
import type { RealtimeStatus } from '@/lib/echo';
import { cn } from '@/lib/utils';
import BotConfigModal from './components/BotConfigModal';
import ChatPanel from './components/ChatPanel';
import ContactContextPanel from './components/ContactContextPanel';
import ConversationList from './components/ConversationList';
import IntegrationsModal from './components/IntegrationsModal';
import type {
    ConversationCounts,
    ConversationStatus,
    ConversationTab,
    CrmAgent,
    CrmConversation,
    CrmMessage,
    CrmQuickReply,
    CrmSucursal,
    CrmTag,
    FixSaleContextData,
    FixSaleWhatsAppTemplate,
} from './types';

interface CrmInboxIndexProps {
    agents: CrmAgent[];
    sucursales: CrmSucursal[];
    tags: CrmTag[];
    quickReplies: CrmQuickReply[];
    whatsappTemplates?: FixSaleWhatsAppTemplate[];
    empresaNombre?: string;
    currencySymbol?: string;
    empresaId: number;
    botEnabled?: boolean;
    canManageIntegrations: boolean;
    availableScopes: string[];
    availableEvents: string[];
    baseUrl: string;
    initialUnreadCount: number;
}

export default function CrmInboxIndex({
    agents,
    sucursales,
    tags: initialTags,
    quickReplies: initialQuickReplies,
    whatsappTemplates = [],
    empresaNombre = 'FixSale',
    currencySymbol = '$',
    empresaId,
    botEnabled: initialBotEnabled = false,
    canManageIntegrations,
    availableScopes,
    availableEvents,
    baseUrl,
}: CrmInboxIndexProps) {
    const csrfToken =
        typeof document !== 'undefined'
            ? document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
            : '';

    const [conversations, setConversations] = useState<CrmConversation[]>([]);
    const [counts, setCounts] = useState<ConversationCounts>({
        all: 0,
        mine: 0,
        unassigned: 0,
        resolved: 0,
        unread_total: 0,
    });
    const [selectedConversation, setSelectedConversation] = useState<CrmConversation | null>(null);
    const [messages, setMessages] = useState<CrmMessage[]>([]);
    const [fixSaleContext, setFixSaleContext] = useState<FixSaleContextData | null>(null);
    const [composerDraft, setComposerDraft] = useState<string | null>(null);

    const [tab, setTab] = useState<ConversationTab>('all');
    const [search, setSearch] = useState('');
    const [tagId, setTagId] = useState('');
    const [sucursalId, setSucursalId] = useState('');
    const [showContextPanel, setShowContextPanel] = useState(true);

    const [tags, setTags] = useState<CrmTag[]>(initialTags);
    const [quickReplies, setQuickReplies] = useState<CrmQuickReply[]>(initialQuickReplies);

    const [loadingConversations, setLoadingConversations] = useState(true);
    const [loadingMessages, setLoadingMessages] = useState(false);
    const [loadingContext, setLoadingContext] = useState(false);
    const [sending, setSending] = useState(false);

    const [integrationsOpen, setIntegrationsOpen] = useState(false);
    const [botModalOpen, setBotModalOpen] = useState(false);
    const [botEnabled, setBotEnabled] = useState(initialBotEnabled);
    const [newChatOpen, setNewChatOpen] = useState(false);
    const [newChatPhone, setNewChatPhone] = useState('');
    const [newChatName, setNewChatName] = useState('');
    const [newChatSucursalId, setNewChatSucursalId] = useState<string>(
        sucursales[0] ? String(sucursales[0].id) : '',
    );
    const [newChatBody, setNewChatBody] = useState('');
    const [startingChat, setStartingChat] = useState(false);
    const [realtimeStatus, setRealtimeStatus] = useState<RealtimeStatus>(() =>
        typeof window !== 'undefined' && getEcho() && empresaId ? 'connecting' : 'fallback',
    );

    const lastMessageIdRef = useRef<number>(0);
    const selectedConversationIdRef = useRef<number | null>(null);

    useEffect(() => {
        selectedConversationIdRef.current = selectedConversation?.id ?? null;
    }, [selectedConversation?.id]);

    const connectedBranchesCount = useMemo(
        () => sucursales.filter((s) => s.whatsapp_status === 'connected').length,
        [sucursales],
    );

    const fetchConversations = useCallback(
        async (silent = false) => {
            if (!silent) {
                setLoadingConversations(true);
            }

            try {
                const params = new URLSearchParams({ tab });

                if (search.trim()) {
                    params.set('search', search.trim());
                }

                if (tagId) {
                    params.set('tag_id', tagId);
                }

                if (sucursalId) {
                    params.set('sucursal_id', sucursalId);
                }

                const res = await fetch(`/admin/crm-inbox/api/conversations?${params.toString()}`, {
                    headers: { Accept: 'application/json' },
                });

                if (!res.ok) {
                    return;
                }

                const json = await res.json();

                setConversations(json.conversations ?? []);

                if (json.counts) {
                    setCounts(json.counts);
                }
            } finally {
                if (!silent) {
                    setLoadingConversations(false);
                }
            }
        },
        [tab, search, tagId, sucursalId],
    );

    const fetchMessages = useCallback(async (convId: number, deltaOnly = false) => {
        if (!deltaOnly) {
            setLoadingMessages(true);
            lastMessageIdRef.current = 0;
        }

        try {
            const params = new URLSearchParams();

            if (deltaOnly && lastMessageIdRef.current > 0) {
                params.set('after_id', String(lastMessageIdRef.current));
                params.set('poll', '1');
            }

            const res = await fetch(
                `/admin/crm-inbox/api/conversations/${convId}/messages?${params.toString()}`,
                { headers: { Accept: 'application/json' } },
            );

            if (!res.ok) {
                return;
            }

            const json = await res.json();
            const incoming: CrmMessage[] = json.messages ?? [];

            if (deltaOnly) {
                if (incoming.length > 0) {
                    setMessages((prev) => {
                        const existingIds = new Set(prev.map((m) => m.id));

                        return [...prev, ...incoming.filter((m) => !existingIds.has(m.id))];
                    });
                    lastMessageIdRef.current = incoming[incoming.length - 1].id;
                }
            } else {
                setMessages(incoming);
                lastMessageIdRef.current =
                    incoming.length > 0 ? incoming[incoming.length - 1].id : 0;
            }

            if (json.conversation) {
                setSelectedConversation(json.conversation);
            }
        } finally {
            if (!deltaOnly) {
                setLoadingMessages(false);
            }
        }
    }, []);

    const fetchContactContext = useCallback(async (contactId: number) => {
        setLoadingContext(true);

        try {
            const res = await fetch(`/admin/crm-inbox/api/contacts/${contactId}/context`, {
                headers: { Accept: 'application/json' },
            });

            if (res.ok) {
                const json = await res.json();

                setFixSaleContext(json.fixsale_context ?? null);
            }
        } finally {
            setLoadingContext(false);
        }
    }, []);

    useEffect(() => {
        let cancelled = false;

        const run = async () => {
            try {
                const params = new URLSearchParams({ tab });

                if (search.trim()) {
                    params.set('search', search.trim());
                }

                if (tagId) {
                    params.set('tag_id', tagId);
                }

                if (sucursalId) {
                    params.set('sucursal_id', sucursalId);
                }

                const res = await fetch(`/admin/crm-inbox/api/conversations?${params.toString()}`, {
                    headers: { Accept: 'application/json' },
                });

                if (!res.ok || cancelled) {
                    return;
                }

                const json = await res.json();

                if (cancelled) {
                    return;
                }

                setConversations(json.conversations ?? []);

                if (json.counts) {
                    setCounts(json.counts);
                }
            } finally {
                if (!cancelled) {
                    setLoadingConversations(false);
                }
            }
        };

        void run();

        return () => {
            cancelled = true;
        };
    }, [tab, search, tagId, sucursalId]);

    const fetchConversationsRef = useRef(fetchConversations);

    useEffect(() => {
        fetchConversationsRef.current = fetchConversations;
    }, [fetchConversations]);

    // Suscripción WebSocket en tiempo real (Laravel Reverb)
    useEffect(() => {
        const echo = getEcho();

        if (!echo || !empresaId) {
            return;
        }

        const pusherConn = (
            echo.connector as {
                pusher?: {
                    connection?: {
                        state?: string;
                        bind?: (ev: string, cb: (s: { current?: string }) => void) => void;
                        unbind?: (ev: string, cb: (s: { current?: string }) => void) => void;
                    };
                };
            }
        )?.pusher?.connection;

        const syncConnState = (state?: string) => {
            if (state === 'connected') {
                setRealtimeStatus('connected');
            } else if (state === 'connecting' || state === 'initialized') {
                setRealtimeStatus('connecting');
            } else {
                setRealtimeStatus('fallback');
            }
        };

        syncConnState(pusherConn?.state);

        const handleStateChange = (states: { current?: string }) => {
            syncConnState(states?.current);
        };

        pusherConn?.bind?.('state_change', handleStateChange);

        const channelName = `crm-inbox.empresa.${empresaId}`;
        const channel = echo.private(channelName);

        channel.subscribed(() => {
            setRealtimeStatus('connected');
        });

        channel.error(() => {
            setRealtimeStatus('fallback');
        });

        const appendMessageIfActive = (
            conv: CrmConversation | undefined,
            msg: CrmMessage | undefined,
        ) => {
            if (!conv || !msg) {
                return;
            }

            if (selectedConversationIdRef.current === conv.id) {
                setMessages((prev) => (prev.some((m) => m.id === msg.id) ? prev : [...prev, msg]));
                lastMessageIdRef.current = Math.max(lastMessageIdRef.current, msg.id);
                setSelectedConversation(conv);
            }
        };

        channel.listen(
            '.message.received',
            (payload: { conversation?: CrmConversation; message?: CrmMessage }) => {
                const conv = payload.conversation;
                const msg = payload.message;

                appendMessageIfActive(conv, msg);

                if (
                    conv &&
                    selectedConversationIdRef.current === conv.id &&
                    document.visibilityState === 'visible'
                ) {
                    fetch(`/admin/crm-inbox/api/conversations/${conv.id}`, {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({ mark_read: true }),
                    }).catch(() => {});
                }

                fetchConversationsRef.current(true);
            },
        );

        channel.listen(
            '.message.sent',
            (payload: { conversation?: CrmConversation; message?: CrmMessage }) => {
                appendMessageIfActive(payload.conversation, payload.message);
                fetchConversationsRef.current(true);
            },
        );

        channel.listen(
            '.message.status',
            (payload: {
                conversation_id: number;
                message_id: number;
                status: CrmMessage['status'];
            }) => {
                if (selectedConversationIdRef.current === payload.conversation_id) {
                    setMessages((prev) =>
                        prev.map((m) =>
                            m.id === payload.message_id ? { ...m, status: payload.status } : m,
                        ),
                    );
                }
            },
        );

        channel.listen('.conversation.updated', (payload: { conversation?: CrmConversation }) => {
            const updated = payload.conversation;

            if (!updated) {
                return;
            }

            if (selectedConversationIdRef.current === updated.id) {
                setSelectedConversation(updated);
            }

            fetchConversationsRef.current(true);
        });

        return () => {
            pusherConn?.unbind?.('state_change', handleStateChange);
            echo.leave(channelName);
        };
    }, [empresaId, csrfToken]);

    // Respaldo por polling de 8 s únicamente cuando WebSocket no está conectado
    useEffect(() => {
        if (realtimeStatus === 'connected') {
            return;
        }

        const timer = window.setInterval(() => {
            if (typeof document !== 'undefined' && document.visibilityState !== 'visible') {
                return;
            }

            fetchConversations(true);

            if (selectedConversation?.id) {
                fetchMessages(selectedConversation.id, true);
            }
        }, 8000);

        return () => window.clearInterval(timer);
    }, [realtimeStatus, fetchConversations, fetchMessages, selectedConversation?.id]);

    const handleSelectConversation = (conv: CrmConversation) => {
        setSelectedConversation(conv);
        fetchMessages(conv.id, false);
        fetchContactContext(conv.contact_id);
        setConversations((prev) =>
            prev.map((c) => (c.id === conv.id ? { ...c, unread_count: 0 } : c)),
        );
    };

    const handleSendMessage = async ({
        body,
        isInternalNote,
        file,
        isPtt = false,
        audioDuration = 0,
    }: {
        body: string;
        isInternalNote: boolean;
        file: File | null;
        isPtt?: boolean;
        audioDuration?: number;
    }): Promise<boolean> => {
        if (!selectedConversation) {
            return false;
        }

        setSending(true);

        try {
            const form = new FormData();

            if (body) {
                form.append('body', body);
            }

            form.append('is_internal_note', isInternalNote ? '1' : '0');

            if (isPtt) {
                form.append('is_ptt', '1');
                form.append('audio_duration', String(Math.max(1, Math.round(audioDuration))));
            }

            if (file) {
                form.append('file', file);
            }

            const res = await fetch(
                `/admin/crm-inbox/api/conversations/${selectedConversation.id}/messages`,
                {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: form,
                },
            );

            const json = await res.json();

            if (!res.ok) {
                toast.error(json.message || 'Error enviando mensaje');

                return false;
            }

            if (json.message) {
                setMessages((prev) => [...prev, json.message]);
                lastMessageIdRef.current = json.message.id;
            }

            if (json.conversation) {
                setSelectedConversation(json.conversation);
            }

            fetchConversations(true);

            return true;
        } finally {
            setSending(false);
        }
    };

    const handleSendDocument = async (type: 'repair_order' | 'sale', recordId: number) => {
        if (!selectedConversation) {
            return;
        }

        const res = await fetch(
            `/admin/crm-inbox/api/conversations/${selectedConversation.id}/send-document`,
            {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    type,
                    record_id: recordId,
                }),
            },
        );
        const json = await res.json();

        if (!res.ok) {
            toast.error(json.message || 'No se pudo enviar el comprobante PDF');

            return;
        }

        if (json.message) {
            setMessages((prev) =>
                prev.some((m) => m.id === json.message.id) ? prev : [...prev, json.message],
            );
            lastMessageIdRef.current = Math.max(lastMessageIdRef.current, json.message.id);
        }

        if (json.conversation) {
            setSelectedConversation(json.conversation);
        }

        fetchConversations(true);
        toast.success('Comprobante PDF enviado al chat');
    };

    const handleUpdateConversation = async (payload: {
        status?: ConversationStatus;
        assigned_user_id?: number | null;
        tag_ids?: number[];
        bot_paused?: boolean;
    }) => {
        if (!selectedConversation) {
            return;
        }

        const res = await fetch(`/admin/crm-inbox/api/conversations/${selectedConversation.id}`, {
            method: 'PATCH',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify(payload),
        });
        const json = await res.json();

        if (res.ok && json.conversation) {
            setSelectedConversation(json.conversation);
            fetchConversations(true);
            toast.success('Conversación actualizada');
        }
    };

    const handleSaveContact = async (payload: {
        name: string;
        email: string;
        notes: string;
        external_ref: string;
    }) => {
        if (!selectedConversation?.contact) {
            return;
        }

        const res = await fetch(
            `/admin/crm-inbox/api/contacts/${selectedConversation.contact.id}`,
            {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify(payload),
            },
        );
        const json = await res.json();

        if (res.ok && json.contact) {
            setSelectedConversation((prev) => (prev ? { ...prev, contact: json.contact } : prev));
            fetchConversations(true);
            toast.success('Contacto guardado');
        } else {
            toast.error(json.message || 'Error guardando contacto');
        }
    };

    const handlePromoteToClient = async () => {
        if (!selectedConversation?.contact) {
            return;
        }

        const res = await fetch(
            `/admin/crm-inbox/api/contacts/${selectedConversation.contact.id}/promote-client`,
            {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
            },
        );
        const json = await res.json();

        if (res.ok) {
            setFixSaleContext(json.fixsale_context ?? null);
            toast.success('Contacto registrado como Cliente en FixSale');
        } else {
            toast.error(json.message || 'No se pudo registrar el cliente');
        }
    };

    const handleCreateTag = async (name: string, color: string) => {
        const res = await fetch('/admin/crm-inbox/api/tags', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({ name, color }),
        });
        const json = await res.json();

        if (res.ok && json.tag) {
            setTags((prev) =>
                prev.some((t) => t.id === json.tag.id) ? prev : [...prev, json.tag],
            );
            toast.success('Etiqueta creada');
        }
    };

    const handleDeleteTag = async (id: number) => {
        const res = await fetch(`/admin/crm-inbox/api/tags/${id}`, {
            method: 'DELETE',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
        });

        if (res.ok) {
            setTags((prev) => prev.filter((t) => t.id !== id));

            if (tagId === String(id)) {
                setTagId('');
            }

            setSelectedConversation((prev) =>
                prev ? { ...prev, tags: prev.tags.filter((t) => t.id !== id) } : prev,
            );
            fetchConversations(true);
            toast.success('Etiqueta eliminada');
        }
    };

    const handleCreateQuickReply = async (shortcut: string, title: string, body: string) => {
        const res = await fetch('/admin/crm-inbox/api/quick-replies', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({ shortcut, title, body }),
        });
        const json = await res.json();

        if (res.ok && json.quick_reply) {
            setQuickReplies((prev) => [
                ...prev.filter((q) => q.id !== json.quick_reply.id),
                json.quick_reply,
            ]);
            toast.success('Respuesta rápida guardada');
        }
    };

    const handleDeleteQuickReply = async (id: number) => {
        const res = await fetch(`/admin/crm-inbox/api/quick-replies/${id}`, {
            method: 'DELETE',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
        });

        if (res.ok) {
            setQuickReplies((prev) => prev.filter((q) => q.id !== id));
            toast.success('Respuesta rápida eliminada');
        }
    };

    const handleStartNewChat = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!newChatPhone.trim() || !newChatBody.trim()) {
            return;
        }

        setStartingChat(true);

        try {
            const res = await fetch('/admin/crm-inbox/api/conversations', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    phone: newChatPhone.trim(),
                    name: newChatName.trim() || null,
                    sucursal_id: newChatSucursalId ? Number(newChatSucursalId) : null,
                    body: newChatBody.trim(),
                }),
            });
            const json = await res.json();

            if (!res.ok) {
                toast.error(json.message || 'No se pudo iniciar la conversación');

                return;
            }

            setNewChatOpen(false);
            setNewChatPhone('');
            setNewChatName('');
            setNewChatBody('');
            await fetchConversations(true);

            if (json.conversation) {
                handleSelectConversation(json.conversation);
            }

            toast.success('Mensaje enviado');
        } finally {
            setStartingChat(false);
        }
    };

    return (
        <>
            <Head title="CRM Inbox Multiagente" />

            {/* Workspace unificado de altura completa */}
            <div className="flex h-[calc(100vh-7.5rem)] min-h-[600px] w-full flex-col overflow-hidden rounded-xl border bg-card shadow-sm lg:h-[calc(100vh-8.25rem)]">
                {/* Barra superior compacta y ordenada */}
                <div className="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b bg-card px-4 py-2.5">
                    <div className="flex min-w-0 flex-wrap items-center gap-3">
                        <div className="flex items-center gap-2.5">
                            <div className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                                <MessageSquare className="size-4" />
                            </div>
                            <div className="leading-tight">
                                <div className="flex items-center gap-2">
                                    <h1 className="text-sm font-semibold tracking-tight">
                                        CRM Inbox
                                    </h1>
                                    <span className="hidden text-xs text-muted-foreground sm:inline">
                                        · {empresaNombre}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div className="hidden h-4 w-px bg-border sm:block" />

                        {/* Indicadores de estado discretos */}
                        <div className="flex flex-wrap items-center gap-2">
                            <span
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-medium',
                                    realtimeStatus === 'connected'
                                        ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                        : 'border-amber-500/35 bg-amber-500/10 text-amber-700 dark:text-amber-300',
                                )}
                                title={
                                    realtimeStatus === 'connected'
                                        ? 'Conectado en tiempo real por WebSockets (Reverb)'
                                        : 'WebSocket inactivo: actualizando automáticamente cada 8 segundos'
                                }
                            >
                                <Radio
                                    className={cn(
                                        'size-3',
                                        realtimeStatus === 'connected' && 'animate-pulse',
                                    )}
                                />
                                {realtimeStatus === 'connected' ? 'En vivo' : 'Polling 8s'}
                            </span>

                            <Link
                                href="/admin/integrations/whatsapp"
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-medium transition-colors',
                                    connectedBranchesCount > 0
                                        ? 'border-border bg-muted/50 text-foreground/85 hover:bg-muted'
                                        : 'border-amber-500/40 bg-amber-500/15 text-amber-700 hover:bg-amber-500/25 dark:text-amber-300',
                                )}
                            >
                                {connectedBranchesCount > 0 ? (
                                    <>
                                        <Wifi className="size-3 text-emerald-500" />
                                        <span>
                                            {connectedBranchesCount}/{sucursales.length || 1} líneas
                                        </span>
                                    </>
                                ) : (
                                    <>
                                        <WifiOff className="size-3" />
                                        <span>Conectar WhatsApp</span>
                                    </>
                                )}
                            </Link>
                        </div>
                    </div>

                    {/* Botones de herramientas bien espaciados */}
                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            asChild
                            size="sm"
                            variant="outline"
                            className="hidden h-8 gap-1.5 text-xs sm:inline-flex"
                        >
                            <Link href="/admin/integrations/whatsapp">
                                <Smartphone className="size-3.5" />
                                WhatsApp
                            </Link>
                        </Button>

                        {canManageIntegrations && (
                            <>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="h-8 gap-1.5 text-xs"
                                    onClick={() => setBotModalOpen(true)}
                                >
                                    <Bot className="size-3.5" />
                                    <span>Bot y Reglas</span>
                                    <span
                                        className={cn(
                                            'size-2 rounded-full',
                                            botEnabled ? 'bg-emerald-500' : 'bg-muted-foreground/40',
                                        )}
                                    />
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="h-8 gap-1.5 text-xs"
                                    onClick={() => setIntegrationsOpen(true)}
                                >
                                    <KeyRound className="size-3.5" />
                                    <span>API y Webhooks</span>
                                </Button>
                            </>
                        )}
                    </div>
                </div>

                {/* Espacio principal de 3 paneles flexibles */}
                <div className="flex min-h-0 flex-1 overflow-hidden">
                    {/* Panel izquierdo: Conversaciones */}
                    <aside
                        className={cn(
                            'min-h-0 w-full shrink-0 overflow-hidden border-r md:block md:w-[332px] xl:w-[350px]',
                            selectedConversation ? 'hidden md:block' : 'block',
                        )}
                    >
                        <ConversationList
                            conversations={conversations}
                            selectedId={selectedConversation?.id ?? null}
                            onSelect={handleSelectConversation}
                            tab={tab}
                            onTabChange={setTab}
                            counts={counts}
                            search={search}
                            onSearchChange={setSearch}
                            tagId={tagId}
                            onTagIdChange={setTagId}
                            sucursalId={sucursalId}
                            onSucursalIdChange={setSucursalId}
                            tags={tags}
                            sucursales={sucursales}
                            loading={loadingConversations}
                            onOpenNewChat={() => setNewChatOpen(true)}
                        />
                    </aside>

                    {/* Panel central: Chat */}
                    <section
                        className={cn(
                            'min-h-0 min-w-0 flex-1 overflow-hidden',
                            selectedConversation ? 'block' : 'hidden md:block',
                        )}
                    >
                        <ChatPanel
                            conversation={selectedConversation}
                            messages={messages}
                            agents={agents}
                            tags={tags}
                            quickReplies={quickReplies}
                            whatsappTemplates={whatsappTemplates}
                            externalDraft={composerDraft}
                            onExternalDraftConsumed={() => setComposerDraft(null)}
                            loadingMessages={loadingMessages}
                            sending={sending}
                            showContextPanel={showContextPanel}
                            onToggleContextPanel={() => setShowContextPanel((prev) => !prev)}
                            onBack={() => setSelectedConversation(null)}
                            onOpenNewChat={() => setNewChatOpen(true)}
                            onSendMessage={handleSendMessage}
                            onUpdateConversation={handleUpdateConversation}
                        />
                    </section>

                    {/* Panel derecho colapsable: Contexto FixSale y CRM */}
                    {showContextPanel && (
                        <aside className="hidden min-h-0 shrink-0 overflow-hidden border-l lg:block lg:w-[330px] xl:w-[360px]">
                            <ContactContextPanel
                                contact={selectedConversation?.contact ?? null}
                                fixSaleContext={fixSaleContext}
                                loadingContext={loadingContext}
                                currencySymbol={currencySymbol}
                                tags={tags}
                                quickReplies={quickReplies}
                                onSaveContact={handleSaveContact}
                                onPromoteToClient={handlePromoteToClient}
                                onInsertDraft={(text) => setComposerDraft(text)}
                                onSendDocument={handleSendDocument}
                                onCreateTag={handleCreateTag}
                                onDeleteTag={handleDeleteTag}
                                onCreateQuickReply={handleCreateQuickReply}
                                onDeleteQuickReply={handleDeleteQuickReply}
                            />
                        </aside>
                    )}
                </div>
            </div>

            {/* Modal Nuevo Chat */}
            <Dialog open={newChatOpen} onOpenChange={setNewChatOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Nuevo chat por WhatsApp</DialogTitle>
                        <DialogDescription>
                            Envía el primer mensaje a un número para abrir la conversación en CRM Inbox.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={handleStartNewChat} className="space-y-4 pt-1">
                        <div className="space-y-1.5">
                            <Label className="text-xs font-medium">
                                Teléfono (con o sin código de país)
                            </Label>
                            <Input
                                value={newChatPhone}
                                onChange={(e) => setNewChatPhone(e.target.value)}
                                placeholder="584121234567"
                                className="h-9 text-sm"
                                required
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label className="text-xs font-medium">
                                Nombre del contacto (opcional)
                            </Label>
                            <Input
                                value={newChatName}
                                onChange={(e) => setNewChatName(e.target.value)}
                                placeholder="Juan Pérez"
                                className="h-9 text-sm"
                            />
                        </div>
                        {sucursales.length > 0 && (
                            <div className="space-y-1.5">
                                <Label className="text-xs font-medium">Sucursal emisora</Label>
                                <Select
                                    value={newChatSucursalId}
                                    onValueChange={setNewChatSucursalId}
                                >
                                    <SelectTrigger className="h-9 text-sm">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {sucursales.map((s) => (
                                            <SelectItem key={s.id} value={String(s.id)}>
                                                {s.nombre}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        )}
                        <div className="space-y-1.5">
                            <Label className="text-xs font-medium">Mensaje inicial</Label>
                            <Textarea
                                value={newChatBody}
                                onChange={(e) => setNewChatBody(e.target.value)}
                                rows={4}
                                placeholder="Hola, te escribimos desde FixSale..."
                                className="text-sm"
                                required
                            />
                        </div>
                        <DialogFooter className="pt-1">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setNewChatOpen(false)}
                            >
                                Cancelar
                            </Button>
                            <Button
                                type="submit"
                                disabled={startingChat}
                                className="gap-1.5 bg-emerald-600 text-white hover:bg-emerald-700"
                            >
                                {startingChat && <Loader2 className="size-3.5 animate-spin" />}
                                {startingChat ? 'Enviando...' : 'Enviar y abrir chat'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Modales de configuración */}
            {canManageIntegrations && (
                <>
                    <BotConfigModal
                        open={botModalOpen}
                        onOpenChange={setBotModalOpen}
                        sucursales={sucursales}
                        tags={tags}
                        agents={agents}
                        csrfToken={csrfToken}
                        onBotStatusChanged={setBotEnabled}
                    />
                    <IntegrationsModal
                        open={integrationsOpen}
                        onOpenChange={setIntegrationsOpen}
                        sucursales={sucursales}
                        availableScopes={availableScopes}
                        availableEvents={availableEvents}
                        baseUrl={baseUrl}
                        csrfToken={csrfToken}
                    />
                </>
            )}
        </>
    );
}
