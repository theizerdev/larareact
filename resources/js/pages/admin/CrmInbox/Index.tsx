import { Head, Link } from '@inertiajs/react';
import { Bot, KeyRound, MessageSquare, Radio, Smartphone, Wifi, WifiOff } from 'lucide-react';
import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { ModuleHeader } from '@/components/module-header';
import { Badge } from '@/components/ui/badge';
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
import { getEcho, type RealtimeStatus } from '@/lib/echo';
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
    const [realtimeStatus, setRealtimeStatus] = useState<RealtimeStatus>('connecting');

    const lastMessageIdRef = useRef<number>(0);
    const selectedConversationIdRef = useRef<number | null>(null);
    selectedConversationIdRef.current = selectedConversation?.id ?? null;

    const connectedBranchesCount = useMemo(
        () => sucursales.filter((s) => s.whatsapp_status === 'connected').length,
        [sucursales],
    );

    const fetchConversations = useCallback(
        async (silent = false) => {
            if (!silent) setLoadingConversations(true);
            try {
                const params = new URLSearchParams({ tab });
                if (search.trim()) params.set('search', search.trim());
                if (tagId) params.set('tag_id', tagId);
                if (sucursalId) params.set('sucursal_id', sucursalId);

                const res = await fetch(`/admin/crm-inbox/api/conversations?${params.toString()}`, {
                    headers: { Accept: 'application/json' },
                });
                if (!res.ok) return;
                const json = await res.json();
                setConversations(json.conversations ?? []);
                if (json.counts) setCounts(json.counts);
            } finally {
                if (!silent) setLoadingConversations(false);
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
            if (!res.ok) return;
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
            if (!deltaOnly) setLoadingMessages(false);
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
        fetchConversations(false);
    }, [fetchConversations]);

    const fetchConversationsRef = useRef(fetchConversations);
    fetchConversationsRef.current = fetchConversations;

    // Suscripción WebSocket en tiempo real (Laravel Reverb)
    useEffect(() => {
        const echo = getEcho();
        if (!echo || !empresaId) {
            setRealtimeStatus('fallback');
            return;
        }

        const pusherConn = (echo.connector as { pusher?: { connection?: { state?: string; bind?: (ev: string, cb: (s: { current?: string }) => void) => void; unbind?: (ev: string, cb: (s: { current?: string }) => void) => void } } })?.pusher?.connection;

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

        const appendMessageIfActive = (conv: CrmConversation | undefined, msg: CrmMessage | undefined) => {
            if (!conv || !msg) return;
            if (selectedConversationIdRef.current === conv.id) {
                setMessages((prev) => (prev.some((m) => m.id === msg.id) ? prev : [...prev, msg]));
                lastMessageIdRef.current = Math.max(lastMessageIdRef.current, msg.id);
                setSelectedConversation(conv);
            }
        };

        channel.listen('.message.received', (payload: { conversation?: CrmConversation; message?: CrmMessage }) => {
            const conv = payload.conversation;
            const msg = payload.message;
            appendMessageIfActive(conv, msg);

            if (conv && selectedConversationIdRef.current === conv.id && document.visibilityState === 'visible') {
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
        });

        channel.listen('.message.sent', (payload: { conversation?: CrmConversation; message?: CrmMessage }) => {
            appendMessageIfActive(payload.conversation, payload.message);
            fetchConversationsRef.current(true);
        });

        channel.listen('.message.status', (payload: { conversation_id: number; message_id: number; status: CrmMessage['status'] }) => {
            if (selectedConversationIdRef.current === payload.conversation_id) {
                setMessages((prev) =>
                    prev.map((m) => (m.id === payload.message_id ? { ...m, status: payload.status } : m)),
                );
            }
        });

        channel.listen('.conversation.updated', (payload: { conversation?: CrmConversation }) => {
            const updated = payload.conversation;
            if (!updated) return;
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
    }: {
        body: string;
        isInternalNote: boolean;
        file: File | null;
    }): Promise<boolean> => {
        if (!selectedConversation) return false;
        setSending(true);
        try {
            const form = new FormData();
            if (body) form.append('body', body);
            form.append('is_internal_note', isInternalNote ? '1' : '0');
            if (file) form.append('file', file);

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

    const handleUpdateConversation = async (payload: {
        status?: ConversationStatus;
        assigned_user_id?: number | null;
        tag_ids?: number[];
        bot_paused?: boolean;
    }) => {
        if (!selectedConversation) return;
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
        if (!selectedConversation?.contact) return;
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
        if (!selectedConversation?.contact) return;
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
        if (!newChatPhone.trim() || !newChatBody.trim()) return;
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

            <div className="space-y-4 w-full">
                <Breadcrumbs breadcrumbs={[{ title: 'CRM Inbox', href: '/admin/crm-inbox' }]} />

                <ModuleHeader
                    icon={<MessageSquare className="size-6 text-white" />}
                    title="CRMInbox Multiagente"
                    description={`Bandeja compartida de WhatsApp para ${empresaNombre} · Clientes, Taller de Reparaciones y POS en un solo lugar.`}
                    colorClassName="bg-gradient-to-r from-emerald-600 via-teal-600 to-cyan-700 dark:from-emerald-700 dark:via-teal-700 dark:to-cyan-800 shadow-sm"
                >
                    <div className="flex flex-wrap items-center gap-2">
                        {realtimeStatus === 'connected' ? (
                            <Badge className="bg-emerald-500/25 hover:bg-emerald-500/30 text-white border-emerald-200/40 gap-1.5 px-2.5 py-1 text-xs">
                                <Radio className="size-3.5 animate-pulse" />
                                Tiempo real (WS)
                            </Badge>
                        ) : (
                            <Badge className="bg-amber-500/80 hover:bg-amber-500 text-white border-white/25 gap-1.5 px-2.5 py-1 text-xs">
                                <Radio className="size-3.5" />
                                Respaldo Polling
                            </Badge>
                        )}

                        {connectedBranchesCount > 0 ? (
                            <Badge className="bg-white/15 hover:bg-white/20 text-white border-white/25 gap-1.5 px-2.5 py-1 text-xs">
                                <Wifi className="size-3.5" />
                                {connectedBranchesCount}/{sucursales.length || 1} líneas activas
                            </Badge>
                        ) : (
                            <Link href="/admin/integrations/whatsapp">
                                <Badge className="bg-amber-500/90 hover:bg-amber-500 text-white border-white/25 gap-1.5 px-2.5 py-1 text-xs cursor-pointer">
                                    <WifiOff className="size-3.5" />
                                    Conectar WhatsApp
                                </Badge>
                            </Link>
                        )}

                        <Link href="/admin/integrations/whatsapp">
                            <Button
                                size="sm"
                                variant="secondary"
                                className="bg-white/15 hover:bg-white/25 text-white border border-white/20 gap-1.5 h-8 text-xs"
                            >
                                <Smartphone className="size-3.5" />
                                Centro WhatsApp
                            </Button>
                        </Link>

                        {canManageIntegrations && (
                            <>
                                <Button
                                    size="sm"
                                    variant="secondary"
                                    className="bg-white/15 hover:bg-white/25 text-white border border-white/20 gap-1.5 h-8 text-xs"
                                    onClick={() => setBotModalOpen(true)}
                                >
                                    <Bot className="size-3.5" />
                                    Bot & Reglas
                                    <span
                                        className={`size-2 rounded-full ${botEnabled ? 'bg-emerald-300' : 'bg-slate-300/60'}`}
                                    />
                                </Button>
                                <Button
                                    size="sm"
                                    variant="secondary"
                                    className="bg-white/15 hover:bg-white/25 text-white border border-white/20 gap-1.5 h-8 text-xs"
                                    onClick={() => setIntegrationsOpen(true)}
                                >
                                    <KeyRound className="size-3.5" />
                                    API Keys & Webhooks
                                </Button>
                            </>
                        )}
                    </div>
                </ModuleHeader>

                {/* Diseño profesional de 3 columnas */}
                <div className="grid grid-cols-1 lg:grid-cols-12 rounded-xl border bg-card shadow-sm overflow-hidden h-[calc(100vh-14.5rem)] min-h-[560px]">
                    <div className="lg:col-span-3 min-h-0 overflow-hidden">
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
                    </div>

                    <div className="lg:col-span-6 min-h-0 overflow-hidden">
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
                            onSendMessage={handleSendMessage}
                            onUpdateConversation={handleUpdateConversation}
                        />
                    </div>

                    <div className="lg:col-span-3 min-h-0 overflow-hidden">
                        <ContactContextPanel
                            contact={selectedConversation?.contact ?? null}
                            fixSaleContext={fixSaleContext}
                            loadingContext={loadingContext}
                            tags={tags}
                            quickReplies={quickReplies}
                            onSaveContact={handleSaveContact}
                            onPromoteToClient={handlePromoteToClient}
                            onInsertDraft={(text) => setComposerDraft(text)}
                            onCreateTag={handleCreateTag}
                            onCreateQuickReply={handleCreateQuickReply}
                            onDeleteQuickReply={handleDeleteQuickReply}
                        />
                    </div>
                </div>
            </div>

            {/* Modal Nuevo Chat */}
            <Dialog open={newChatOpen} onOpenChange={setNewChatOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Nuevo chat por WhatsApp</DialogTitle>
                        <DialogDescription>
                            Envía el primer mensaje a un teléfono para abrir la conversación en el Inbox.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={handleStartNewChat} className="space-y-3">
                        <div className="space-y-1">
                            <Label className="text-xs">Teléfono (con o sin código de país)</Label>
                            <Input
                                value={newChatPhone}
                                onChange={(e) => setNewChatPhone(e.target.value)}
                                placeholder="584121234567"
                                required
                            />
                        </div>
                        <div className="space-y-1">
                            <Label className="text-xs">Nombre del contacto (opcional)</Label>
                            <Input
                                value={newChatName}
                                onChange={(e) => setNewChatName(e.target.value)}
                                placeholder="Juan Pérez"
                            />
                        </div>
                        {sucursales.length > 0 && (
                            <div className="space-y-1">
                                <Label className="text-xs">Sucursal emisora</Label>
                                <Select value={newChatSucursalId} onValueChange={setNewChatSucursalId}>
                                    <SelectTrigger>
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
                        <div className="space-y-1">
                            <Label className="text-xs">Mensaje inicial</Label>
                            <Textarea
                                value={newChatBody}
                                onChange={(e) => setNewChatBody(e.target.value)}
                                rows={3}
                                placeholder="Hola, te escribimos de..."
                                required
                            />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setNewChatOpen(false)}>
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={startingChat}>
                                {startingChat ? 'Enviando...' : 'Enviar y abrir chat'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Modal Integraciones */}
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
