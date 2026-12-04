import { Head } from '@inertiajs/react';
import { KeyRound, MessageSquare } from 'lucide-react';
import React, { useCallback, useEffect, useRef, useState } from 'react';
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
import AdminLayout from '@/layouts/admin-layout';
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
} from './types';

interface CrmInboxIndexProps {
    agents: CrmAgent[];
    sucursales: CrmSucursal[];
    tags: CrmTag[];
    quickReplies: CrmQuickReply[];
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
    const [newChatOpen, setNewChatOpen] = useState(false);
    const [newChatPhone, setNewChatPhone] = useState('');
    const [newChatName, setNewChatName] = useState('');
    const [newChatSucursalId, setNewChatSucursalId] = useState<string>(
        sucursales[0] ? String(sucursales[0].id) : '',
    );
    const [newChatBody, setNewChatBody] = useState('');
    const [startingChat, setStartingChat] = useState(false);

    const lastMessageIdRef = useRef<number>(0);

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
                        const merged = [...prev, ...incoming.filter((m) => !existingIds.has(m.id))];
                        return merged;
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

    // Polling inteligente cada 4 segundos únicamente cuando la pestaña está activa
    useEffect(() => {
        const timer = window.setInterval(() => {
            if (typeof document !== 'undefined' && document.visibilityState !== 'visible') {
                return;
            }
            fetchConversations(true);
            if (selectedConversation?.id) {
                fetchMessages(selectedConversation.id, true);
            }
        }, 4000);

        return () => window.clearInterval(timer);
    }, [fetchConversations, fetchMessages, selectedConversation?.id]);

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
        <AdminLayout breadcrumbs={[{ title: 'CRM Inbox', href: '/admin/crm-inbox' }]}>
            <Head title="CRM Inbox Multiagente" />

            <div className="flex flex-col h-[calc(100vh-5.5rem)] min-h-[580px]">
                {/* Barra superior del módulo */}
                <div className="flex flex-wrap items-center justify-between gap-2 border-b bg-card px-4 py-2.5">
                    <div className="flex items-center gap-2.5">
                        <div className="flex size-8 items-center justify-center rounded-lg bg-primary/10 text-primary">
                            <MessageSquare className="size-4" />
                        </div>
                        <div>
                            <h1 className="text-base font-semibold leading-tight">
                                CRMInbox Multiagente
                            </h1>
                            <p className="text-xs text-muted-foreground">
                                Bandeja compartida de WhatsApp vinculada a clientes y reparaciones de FixSale
                            </p>
                        </div>
                    </div>

                    {canManageIntegrations && (
                        <Button
                            variant="outline"
                            size="sm"
                            className="gap-1.5 text-xs"
                            onClick={() => setIntegrationsOpen(true)}
                        >
                            <KeyRound className="size-3.5" />
                            API Keys & Webhooks
                        </Button>
                    )}
                </div>

                {/* Diseño de 3 columnas */}
                <div className="grid flex-1 min-h-0 grid-cols-1 lg:grid-cols-12">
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
                <IntegrationsModal
                    open={integrationsOpen}
                    onOpenChange={setIntegrationsOpen}
                    sucursales={sucursales}
                    availableScopes={availableScopes}
                    availableEvents={availableEvents}
                    baseUrl={baseUrl}
                    csrfToken={csrfToken}
                />
            )}
        </AdminLayout>
    );
}
