import { Head, Link } from '@inertiajs/react';
import {
    Bell,
    BellOff,
    Loader2,
    MessageSquare,
    Radio,
    Wifi,
    WifiOff,
    UserRoundCheck,
    UserRoundX,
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
    CrmContact,
    CrmConversation,
    CrmMessage,
    CrmPresenceMember,
    CrmQuickReply,
    CrmScheduledMessage,
    CrmSlaConfig,
    CrmSucursal,
    CrmTag,
    FixSaleContextData,
    FixSaleWhatsAppTemplate,
    WorkflowStatus,
} from './types';
import {
    formatPhoneDisplay,
    playNotificationSound,
    showDesktopNotification,
} from './utils';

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
    slaConfig?: CrmSlaConfig;
    canManageIntegrations: boolean;
    availableScopes: string[];
    availableEvents: string[];
    baseUrl: string;
    initialUnreadCount: number;
    currentUserId?: number | null;
    currentUserName?: string | null;
}

export default function CrmInboxIndex({
    agents: initialAgents,
    sucursales,
    tags: initialTags,
    quickReplies: initialQuickReplies,
    whatsappTemplates = [],
    empresaNombre = 'FixSale',
    currencySymbol = '$',
    empresaId,
    botEnabled: initialBotEnabled = false,
    slaConfig: initialSlaConfig,
    canManageIntegrations,
    availableScopes,
    availableEvents,
    baseUrl,
    currentUserId = null,
    currentUserName = null,
}: CrmInboxIndexProps) {
    const [agents, setAgents] = useState(initialAgents);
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
        new: 0,
        due_soon: 0,
        waiting: 0,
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
    const [loadingMoreConversations, setLoadingMoreConversations] = useState(false);
    const [conversationPage, setConversationPage] = useState(1);
    const [hasMoreConversations, setHasMoreConversations] = useState(false);
    const [loadingMessages, setLoadingMessages] = useState(false);
    const [loadingContext, setLoadingContext] = useState(false);
    const [sending, setSending] = useState(false);

    const [integrationsOpen, setIntegrationsOpen] = useState(false);
    const [botModalOpen, setBotModalOpen] = useState(false);
    const [agentAvailability, setAgentAvailability] = useState<'available' | 'unavailable'>(
        initialAgents.find((agent) => agent.id === currentUserId)?.availability ?? 'available',
    );
    const [availabilityUpdating, setAvailabilityUpdating] = useState(false);
    const [pendingDecision, setPendingDecision] = useState<{
        type: 'resolve' | 'reassign' | 'bulk-resolve' | 'bulk-reassign';
        payload: {
            workflow_status?: WorkflowStatus;
            assigned_user_id?: number | null;
            status?: ConversationStatus;
            tag_ids?: number[];
            bot_paused?: boolean;
            conversation_ids?: number[];
            action?: 'assign' | 'status' | 'add_tag' | 'remove_tag';
            tag_id?: number;
        };
    } | null>(null);
    const [decisionReason, setDecisionReason] = useState('');
    const [bulkActionCompleted, setBulkActionCompleted] = useState(0);
    const [botEnabled, setBotEnabled] = useState(initialBotEnabled);
    const [slaConfigState, setSlaConfigState] = useState<CrmSlaConfig>(
        initialSlaConfig ?? { warning_minutes: 10, critical_minutes: 30 },
    );
    const [scheduledMessages, setScheduledMessages] = useState<CrmScheduledMessage[]>([]);
    const [otherViewers, setOtherViewers] = useState<CrmPresenceMember[]>([]);
    const [typingMap, setTypingMap] = useState<Record<number, { name: string; until: number }>>({});
    const [alertsEnabled, setAlertsEnabled] = useState<boolean>(() => {
        if (typeof window === 'undefined') {
            return true;
        }

        return window.localStorage.getItem('crm_inbox_alerts_enabled') !== '0';
    });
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
    const alertsEnabledRef = useRef<boolean>(alertsEnabled);
    const prevUnreadTotalRef = useRef<number>(-1);
    const presenceChannelRef = useRef<{ whisper?: (event: string, data: unknown) => void } | null>(
        null,
    );
    const lastTypingWhisperRef = useRef<number>(0);
    const handleSelectConversationRef = useRef<(conv: CrmConversation) => void>(() => {});

    useEffect(() => {
        selectedConversationIdRef.current = selectedConversation?.id ?? null;
    }, [selectedConversation?.id]);

    useEffect(() => {
        if (!canManageIntegrations) return;

        const params = new URLSearchParams(window.location.search);
        const config = params.get('config');
        if (config === 'integrations') {
            setIntegrationsOpen(true);
        } else if (config === 'bot' || config === 'followups' || config === 'team') {
            setBotModalOpen(true);
        }
    }, [canManageIntegrations]);

    useEffect(() => {
        alertsEnabledRef.current = alertsEnabled;
    }, [alertsEnabled]);

    const typingAgents = useMemo<CrmPresenceMember[]>(
        () =>
            Object.entries(typingMap).map(([id, entry]) => ({
                id: Number(id),
                name: entry.name,
            })),
        [typingMap],
    );

    const hasTypingAgents = typingAgents.length > 0;

    useEffect(() => {
        if (!hasTypingAgents) {
            return;
        }

        const timer = window.setInterval(() => {
            const now = Date.now();

            setTypingMap((prev) => {
                let changed = false;
                const next: Record<number, { name: string; until: number }> = {};

                Object.entries(prev).forEach(([id, entry]) => {
                    if (entry.until > now) {
                        next[Number(id)] = entry;
                    } else {
                        changed = true;
                    }
                });

                return changed ? next : prev;
            });
        }, 1200);

        return () => window.clearInterval(timer);
    }, [hasTypingAgents]);

    const connectedBranchesCount = useMemo(
        () => sucursales.filter((s) => s.whatsapp_status === 'connected').length,
        [sucursales],
    );

    const fetchConversations = useCallback(
        async (silent = false, loadMore = false) => {
            if (!silent) {
                setLoadingConversations(true);
            }

            if (loadMore) {
                setLoadingMoreConversations(true);
            }

            try {
                const nextPage = loadMore ? conversationPage + 1 : 1;
                const params = new URLSearchParams({ tab, page: String(nextPage) });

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

                const incoming: CrmConversation[] = json.conversations ?? [];
                setConversations((current) => {
                    if (!loadMore) {
                        return incoming;
                    }

                    const byId = new Map<number, CrmConversation>();
                    current.forEach((conversation) => byId.set(conversation.id, conversation));
                    incoming.forEach((conversation) => byId.set(conversation.id, conversation));

                    return Array.from(byId.values());
                });
                setConversationPage(Number(json.page ?? nextPage));
                setHasMoreConversations(Boolean(json.has_more));

                if (json.agent_loads) {
                    setAgents((current) => current.map((agent) => ({
                        ...agent,
                        open_conversations: Number(json.agent_loads[agent.id] ?? 0),
                    })));
                }

                if (json.counts) {
                    const nextUnread = Number(json.counts.unread_total ?? 0);

                    if (
                        silent &&
                        realtimeStatus !== 'connected' &&
                        alertsEnabledRef.current &&
                        prevUnreadTotalRef.current >= 0 &&
                        nextUnread > prevUnreadTotalRef.current
                    ) {
                        playNotificationSound();
                    }

                    prevUnreadTotalRef.current = nextUnread;
                    setCounts(json.counts);
                }
            } finally {
                if (!silent && !loadMore) {
                    setLoadingConversations(false);
                }

                if (loadMore) {
                    setLoadingMoreConversations(false);
                }
            }
        },
        [tab, search, tagId, sucursalId, realtimeStatus, conversationPage],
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

            if (Array.isArray(json.scheduled_messages)) {
                setScheduledMessages(json.scheduled_messages);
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
                const params = new URLSearchParams({ tab, page: '1' });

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
                setConversationPage(1);
                setHasMoreConversations(Boolean(json.has_more));

                if (json.counts) {
                    prevUnreadTotalRef.current = Number(json.counts.unread_total ?? 0);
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

    const loadMoreConversations = useCallback(() => {
        void fetchConversations(true, true);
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

                const isActiveChat = Boolean(conv && selectedConversationIdRef.current === conv.id);
                const isTabVisible =
                    typeof document === 'undefined' || document.visibilityState === 'visible';

                if (alertsEnabledRef.current && conv && msg && (!isTabVisible || !isActiveChat)) {
                    playNotificationSound();

                    if (!isTabVisible) {
                        const senderTitle =
                            conv.contact?.name ||
                            formatPhoneDisplay(conv.contact?.phone) ||
                            'Nuevo mensaje WhatsApp';
                        const bodyPreview =
                            msg.body?.trim() ||
                            (msg.message_type === 'audio'
                                ? 'Nota de voz'
                                : msg.message_type === 'image'
                                  ? 'Imagen adjunta'
                                  : msg.message_type === 'document'
                                    ? 'Documento adjunto'
                                    : 'Nuevo mensaje en CRM Inbox');

                        showDesktopNotification(senderTitle, bodyPreview, () => {
                            handleSelectConversationRef.current(conv);
                        });
                    }
                }

                if (conv && isActiveChat && isTabVisible) {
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

                if (
                    currentUserId
                    && payload.message?.metadata?.assigned_user_id === currentUserId
                    && payload.conversation
                ) {
                    const assignedChatName = payload.conversation.contact?.name || 'una conversación';
                    toast.info(`Te asignaron el chat de ${assignedChatName}`);
                    if (document.visibilityState !== 'visible') {
                        showDesktopNotification(
                            'Nueva conversación asignada',
                            `Se te asignó el chat de ${assignedChatName}`,
                            () => handleSelectConversationRef.current(payload.conversation!),
                        );
                    }
                }

                const sentScheduledId = payload.message?.metadata?.scheduled_message_id;

                if (
                    typeof sentScheduledId === 'number' &&
                    payload.conversation?.id === selectedConversationIdRef.current
                ) {
                    setScheduledMessages((prev) =>
                        prev.filter((sm) => sm.id !== sentScheduledId),
                    );
                }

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

                    channel.listen(
                        '.agent.availability',
                        (payload: { user_id: number; availability: 'available' | 'unavailable' }) => {
                            setAgents((current) => current.map((agent) =>
                                agent.id === payload.user_id ? { ...agent, availability: payload.availability } : agent
                            ));
                            if (payload.user_id === currentUserId) {
                                setAgentAvailability(payload.availability);
                            }
                        },
                    );
                }
            },
        );

        channel.listen(
            '.message.updated',
            (payload: { conversation_id?: number; message?: CrmMessage }) => {
                const updated = payload.message;

                if (
                    updated &&
                    payload.conversation_id &&
                    selectedConversationIdRef.current === payload.conversation_id
                ) {
                    setMessages((prev) =>
                        prev.map((m) => (m.id === updated.id ? updated : m)),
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

    // PresenceChannel por conversación (colisión de agentes en vivo)
    useEffect(() => {
        const convId = selectedConversation?.id;
        const echo = getEcho();

        if (!convId || !echo) {
            presenceChannelRef.current = null;

            return;
        }

        const channelName = `crm-inbox.conversation.${convId}`;
        const presence = echo.join(channelName);

        presenceChannelRef.current = presence as unknown as {
            whisper?: (event: string, data: unknown) => void;
        };

        presence
            .here((members: CrmPresenceMember[]) => {
                setOtherViewers(members.filter((m) => m.id !== currentUserId));
            })
            .joining((member: CrmPresenceMember) => {
                if (member.id === currentUserId) {
                    return;
                }

                setOtherViewers((prev) =>
                    prev.some((m) => m.id === member.id) ? prev : [...prev, member],
                );
            })
            .leaving((member: CrmPresenceMember) => {
                setOtherViewers((prev) => prev.filter((m) => m.id !== member.id));
                setTypingMap((prev) => {
                    if (!(member.id in prev)) {
                        return prev;
                    }

                    const next = { ...prev };
                    delete next[member.id];

                    return next;
                });
            })
            .listenForWhisper('typing', (data: { id?: number; name?: string }) => {
                if (!data?.id || data.id === currentUserId) {
                    return;
                }

                const agentId = data.id;

                setTypingMap((prev) => ({
                    ...prev,
                    [agentId]: {
                        name: data.name || 'Otro agente',
                        until: Date.now() + 4500,
                    },
                }));
            });

        return () => {
            presenceChannelRef.current = null;
            echo.leave(channelName);
        };
    }, [selectedConversation?.id, currentUserId]);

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

    const handleSelectConversation = useCallback(
        (conv: CrmConversation) => {
            setSelectedConversation(conv);
            setOtherViewers([]);
            setTypingMap({});
            setScheduledMessages([]);
            fetchMessages(conv.id, false);
            fetchContactContext(conv.contact_id);
            setConversations((prev) =>
                prev.map((c) => (c.id === conv.id ? { ...c, unread_count: 0 } : c)),
            );
        },
        [fetchMessages, fetchContactContext],
    );

    const handleOpenConversation = useCallback(async (conversationId: number) => {
        const response = await fetch(`/admin/crm-inbox/api/conversations/${conversationId}`, {
            headers: { Accept: 'application/json' },
        });
        const json = await response.json();
        if (!response.ok || !json.conversation) {
            toast.error(json.message || 'No se pudo abrir la conversación anterior');
            return;
        }
        handleSelectConversation(json.conversation);
    }, [handleSelectConversation]);

    useEffect(() => {
        handleSelectConversationRef.current = handleSelectConversation;
    }, [handleSelectConversation]);

    const handleNotifyTyping = useCallback(() => {
        if (!currentUserId || !presenceChannelRef.current?.whisper) {
            return;
        }

        const now = Date.now();

        if (now - lastTypingWhisperRef.current < 2000) {
            return;
        }

        lastTypingWhisperRef.current = now;
        presenceChannelRef.current.whisper('typing', {
            id: currentUserId,
            name: currentUserName || 'Agente',
        });
    }, [currentUserId, currentUserName]);

    const handleToggleAlerts = () => {
        const next = !alertsEnabled;

        setAlertsEnabled(next);

        if (typeof window !== 'undefined') {
            window.localStorage.setItem('crm_inbox_alerts_enabled', next ? '1' : '0');
        }

        if (next) {
            if (
                typeof window !== 'undefined' &&
                'Notification' in window &&
                Notification.permission === 'default'
            ) {
                Notification.requestPermission().catch(() => {});
            }

            playNotificationSound();
            toast.success('Alertas de sonido y escritorio activadas');
        } else {
            toast.info('Alertas de sonido silenciadas');
        }
    };

    const handleScheduleMessage = async ({
        body,
        scheduledFor,
        replyToMessageId = null,
    }: {
        body: string;
        scheduledFor: string;
        replyToMessageId?: number | null;
    }): Promise<boolean> => {
        if (!selectedConversation) {
            return false;
        }

        const res = await fetch(
            `/admin/crm-inbox/api/conversations/${selectedConversation.id}/scheduled-messages`,
            {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    body,
                    scheduled_for: scheduledFor,
                    reply_to_message_id: replyToMessageId,
                }),
            },
        );
        const json = await res.json();

        if (!res.ok) {
            toast.error(json.message || 'No se pudo programar el mensaje');

            return false;
        }

        if (json.scheduled_message) {
            setScheduledMessages((prev) =>
                [...prev, json.scheduled_message].sort(
                    (a, b) =>
                        new Date(a.scheduled_for).getTime() - new Date(b.scheduled_for).getTime(),
                ),
            );
        }

        toast.success('Mensaje programado correctamente');

        return true;
    };

    const handleCancelScheduledMessage = async (id: number) => {
        const res = await fetch(`/admin/crm-inbox/api/scheduled-messages/${id}`, {
            method: 'DELETE',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
        });

        if (res.ok) {
            setScheduledMessages((prev) => prev.filter((sm) => sm.id !== id));
            toast.success('Envío programado cancelado');
        } else {
            toast.error('No se pudo cancelar el envío programado');
        }
    };

    const handleRetryScheduledMessage = async (id: number) => {
        const scheduled = scheduledMessages.find((message) => message.id === id);

        if (!scheduled) {
            return;
        }

        if (
            scheduled.error_message?.includes('Resultado incierto') &&
            !window.confirm(
                'No se pudo confirmar si WhatsApp aceptó el mensaje. Verifica la conversación antes de reintentar para evitar un duplicado. ¿Deseas reintentarlo?',
            )
        ) {
            return;
        }

        const res = await fetch(`/admin/crm-inbox/api/scheduled-messages/${id}/retry`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
        });
        const json = await res.json();

        if (!res.ok) {
            toast.error(json.message || 'No se pudo reintentar el mensaje');

            return;
        }

        setScheduledMessages((current) =>
            current.map((message) =>
                message.id === id
                    ? {
                          ...message,
                          status: 'pending',
                          scheduled_for: new Date().toISOString(),
                          error_message: null,
                      }
                    : message,
            ),
        );
        toast.success('Mensaje agregado a la cola de reintentos');
    };

    const handleSendMessage = async ({
        body,
        isInternalNote,
        file,
        isPtt = false,
        audioDuration = 0,
        replyToMessageId = null,
    }: {
        body: string;
        isInternalNote: boolean;
        file: File | null;
        isPtt?: boolean;
        audioDuration?: number;
        replyToMessageId?: number | null;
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

            if (replyToMessageId) {
                form.append('reply_to_message_id', String(replyToMessageId));
            }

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
        workflow_status?: WorkflowStatus;
        assigned_user_id?: number | null;
        resolution_reason?: string;
        assignment_reason?: string;
        tag_ids?: number[];
        bot_paused?: boolean;
    }) => {
        if (!selectedConversation) {
            return;
        }

        if (payload.workflow_status === 'resolved' && !payload.resolution_reason) {
            setPendingDecision({ type: 'resolve', payload });
            setDecisionReason('');
            return;
        }
        if (
            payload.assigned_user_id != null
            && selectedConversation.assigned_user_id != null
            && payload.assigned_user_id !== selectedConversation.assigned_user_id
            && !payload.assignment_reason
        ) {
            setPendingDecision({ type: 'reassign', payload });
            setDecisionReason('');
            return;
        }

        await submitConversationUpdate(payload);
    };

    const submitConversationUpdate = async (payload: {
        status?: ConversationStatus;
        workflow_status?: WorkflowStatus;
        assigned_user_id?: number | null;
        resolution_reason?: string;
        assignment_reason?: string;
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
            fetchMessages(selectedConversation.id, true);
            fetchConversations(true);
            toast.success('Conversación actualizada');
        } else {
            toast.error(json.message || 'No se pudo actualizar la conversación');
        }
    };

    const handleConfirmDecision = async () => {
        if (!pendingDecision || !decisionReason.trim()) return;

        const decision = pendingDecision;
        const reason = decisionReason.trim();
        setPendingDecision(null);
        setDecisionReason('');
        if (decision.type === 'bulk-resolve' || decision.type === 'bulk-reassign') {
            const payload = decision.payload as {
                conversation_ids: number[];
                action: 'assign' | 'status' | 'add_tag' | 'remove_tag';
                assigned_user_id?: number | null;
                status?: ConversationStatus;
                tag_id?: number;
            };
            const completed = await handleBulkUpdate(decision.type === 'bulk-resolve'
                ? { ...payload, resolution_reason: reason }
                : { ...payload, assignment_reason: reason });
            if (completed) {
                setBulkActionCompleted((value) => value + 1);
            }
            return;
        }

        const payload = decision.type === 'resolve'
            ? { ...decision.payload, resolution_reason: reason }
            : { ...decision.payload, assignment_reason: reason };
        await submitConversationUpdate(payload);
    };

    const handleBulkUpdate = async (payload: {
        conversation_ids: number[];
        action: 'assign' | 'status' | 'add_tag' | 'remove_tag';
        assigned_user_id?: number | null;
        status?: ConversationStatus;
        resolution_reason?: string;
        assignment_reason?: string;
        tag_id?: number;
    }): Promise<boolean> => {
        const needsResolutionReason = payload.action === 'status' && payload.status === 'resolved';
        const needsAssignmentReason = payload.action === 'assign'
            && payload.assigned_user_id != null
            && conversations.some((conversation) =>
                payload.conversation_ids.includes(conversation.id)
                && conversation.assigned_user_id != null
                && conversation.assigned_user_id !== payload.assigned_user_id
            );
        if (needsResolutionReason || needsAssignmentReason) {
            setPendingDecision({
                type: needsResolutionReason ? 'bulk-resolve' : 'bulk-reassign',
                payload,
            });
            setDecisionReason('');
            return false;
        }

        const res = await fetch('/admin/crm-inbox/api/conversations/bulk-update', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify(payload),
        });
        const json = await res.json();

        if (!res.ok) {
            toast.error(json.message || 'No se pudo completar la acción en lote');

            return false;
        }

        await fetchConversations(true);

        if (
            selectedConversation?.id &&
            payload.conversation_ids.includes(selectedConversation.id)
        ) {
            fetchMessages(selectedConversation.id, false);
        }

        toast.success(`Se actualizaron ${json.updated_count ?? payload.conversation_ids.length} conversaciones`);

        return true;
    };

    const handleToggleAvailability = async () => {
        const nextAvailability = agentAvailability === 'available' ? 'unavailable' : 'available';
        setAvailabilityUpdating(true);
        try {
            const response = await fetch('/admin/crm-inbox/api/agents/availability', {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({ availability: nextAvailability }),
            });
            const json = await response.json();
            if (!response.ok) throw new Error(json.message || 'No se pudo actualizar tu disponibilidad');
            setAgentAvailability(nextAvailability);
            toast.success(nextAvailability === 'available' ? 'Ahora apareces disponible' : 'Te marcaste como no disponible');
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'No se pudo actualizar tu disponibilidad');
        } finally {
            setAvailabilityUpdating(false);
        }
    };

    const handleReactToMessage = async (messageId: number, emoji: string) => {
        const res = await fetch(`/admin/crm-inbox/api/messages/${messageId}/react`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({ emoji }),
        });
        const json = await res.json();

        if (!res.ok) {
            toast.error(json.message || 'No se pudo aplicar la reacción');

            return;
        }

        if (json.message) {
            setMessages((prev) =>
                prev.map((m) => (m.id === json.message.id ? json.message : m)),
            );
        }
    };

    const handleForwardMessage = async (
        messageId: number,
        target: { targetConversationId?: number; phone?: string; sucursalId?: number | null },
    ): Promise<boolean> => {
        const res = await fetch(`/admin/crm-inbox/api/messages/${messageId}/forward`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({
                target_conversation_id: target.targetConversationId ?? null,
                phone: target.phone ?? null,
                sucursal_id: target.sucursalId ?? null,
            }),
        });
        const json = await res.json();

        if (!res.ok) {
            toast.error(json.message || 'No se pudo reenviar el mensaje');

            return false;
        }

        fetchConversations(true);
        toast.success('Mensaje reenviado correctamente');

        return true;
    };

    const handleSendLocation = async (targetSucursalId?: number | null): Promise<boolean> => {
        if (!selectedConversation) {
            return false;
        }

        const res = await fetch(
            `/admin/crm-inbox/api/conversations/${selectedConversation.id}/send-location`,
            {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    sucursal_id: targetSucursalId ?? selectedConversation.sucursal_id ?? null,
                }),
            },
        );
        const json = await res.json();

        if (!res.ok) {
            toast.error(json.message || 'No se pudo enviar la ubicación');

            return false;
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
        toast.success('Ubicación enviada al chat');

        return true;
    };

    const handleRetryMessage = async (messageId: number) => {
        const response = await fetch(`/admin/crm-inbox/api/messages/${messageId}/retry`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
        });
        const json = await response.json();
        if (json.message && typeof json.message === 'object') {
            setMessages((current) => current.some((message) => message.id === json.message.id)
                ? current
                : [...current, json.message]);
        }
        if (!response.ok) {
            toast.error(typeof json.message === 'string'
                ? json.message
                : json.message?.metadata?.error || 'No se pudo reenviar el mensaje');
            return;
        }
        toast.success('Mensaje reenviado a WhatsApp');
    };

    const handleSaveContact = async (payload: {
        name: string;
        email: string;
        notes: string;
        external_ref: string;
        pipeline_stage: NonNullable<CrmContact['pipeline_stage']>;
        pipeline_lost_reason: string;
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
                        {currentUserId && (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                className={cn(
                                    'h-8 gap-1.5 px-2.5 text-xs',
                                    agentAvailability === 'available'
                                        ? 'border-emerald-500/40 text-emerald-700 dark:text-emerald-300'
                                        : 'text-muted-foreground',
                                )}
                                onClick={handleToggleAvailability}
                                disabled={availabilityUpdating}
                                title="Cambiar si Round-Robin puede asignarte chats"
                            >
                                {agentAvailability === 'available'
                                    ? <UserRoundCheck className="size-3.5" />
                                    : <UserRoundX className="size-3.5" />}
                                {availabilityUpdating ? 'Guardando…' : agentAvailability === 'available' ? 'Disponible' : 'No disponible'}
                            </Button>
                        )}
                        <Button
                            type="button"
                            size="icon"
                            variant="outline"
                            className={cn(
                                'h-8 w-8',
                                alertsEnabled
                                    ? 'border-emerald-500/35 text-emerald-600 hover:bg-emerald-500/10 dark:text-emerald-400'
                                    : 'text-muted-foreground',
                            )}
                            onClick={handleToggleAlerts}
                            title={
                                alertsEnabled
                                    ? 'Alertas de sonido y escritorio activas (clic para silenciar)'
                                    : 'Alertas silenciadas (clic para activar)'
                            }
                            aria-label="Alternar alertas de sonido y escritorio"
                        >
                            {alertsEnabled ? (
                                <Bell className="size-3.5" />
                            ) : (
                                <BellOff className="size-3.5" />
                            )}
                        </Button>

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
                            agents={agents}
                            slaConfig={slaConfigState}
                            loading={loadingConversations}
                            hasMore={hasMoreConversations}
                            loadingMore={loadingMoreConversations}
                            onLoadMore={loadMoreConversations}
                            onOpenNewChat={() => setNewChatOpen(true)}
                            onBulkUpdate={handleBulkUpdate}
                            bulkActionCompleted={bulkActionCompleted}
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
                            conversations={conversations}
                            messages={messages}
                            agents={agents}
                            sucursales={sucursales}
                            tags={tags}
                            quickReplies={quickReplies}
                            whatsappTemplates={whatsappTemplates}
                            externalDraft={composerDraft}
                            onExternalDraftConsumed={() => setComposerDraft(null)}
                            loadingMessages={loadingMessages}
                            sending={sending}
                            showContextPanel={showContextPanel}
                            onToggleContextPanel={() => setShowContextPanel((prev) => !prev)}
                            onBack={() => {
                                setSelectedConversation(null);
                                setOtherViewers([]);
                                setTypingMap({});
                                setScheduledMessages([]);
                            }}
                            onOpenNewChat={() => setNewChatOpen(true)}
                            otherViewers={otherViewers}
                            typingAgents={typingAgents}
                            onNotifyTyping={handleNotifyTyping}
                            scheduledMessages={scheduledMessages}
                            onScheduleMessage={handleScheduleMessage}
                            onCancelScheduledMessage={handleCancelScheduledMessage}
                            onRetryScheduledMessage={handleRetryScheduledMessage}
                            onReactToMessage={handleReactToMessage}
                            onForwardMessage={handleForwardMessage}
                            onSendLocation={handleSendLocation}
                            onRetryMessage={handleRetryMessage}
                            onSendMessage={handleSendMessage}
                            onUpdateConversation={handleUpdateConversation}
                        />
                    </section>

                    {/* Panel derecho colapsable: Contexto FixSale y CRM */}
                    {showContextPanel && (
                        <aside className="hidden min-h-0 shrink-0 overflow-hidden border-l lg:block lg:w-[330px] xl:w-[360px]">
                            <ContactContextPanel
                                contact={selectedConversation?.contact ?? null}
                                conversationId={selectedConversation?.id ?? null}
                                sucursalId={selectedConversation?.sucursal_id ?? null}
                                inboundPhotosCount={
                                    messages.filter(
                                        (m) =>
                                            m.direction === 'inbound' &&
                                            m.message_type === 'image',
                                    ).length
                                }
                                fixSaleContext={fixSaleContext}
                                loadingContext={loadingContext}
                                currencySymbol={currencySymbol}
                                tags={tags}
                                agents={agents}
                                quickReplies={quickReplies}
                                onSaveContact={handleSaveContact}
                                onPromoteToClient={handlePromoteToClient}
                                onInsertDraft={(text) => setComposerDraft(text)}
                                onSendDocument={handleSendDocument}
                                onCreateTag={handleCreateTag}
                                onDeleteTag={handleDeleteTag}
                                onCreateQuickReply={handleCreateQuickReply}
                                onDeleteQuickReply={handleDeleteQuickReply}
                                onOpenConversation={handleOpenConversation}
                                onRefreshContext={async () => {
                                    if (selectedConversation?.contact_id) {
                                        await fetchContactContext(selectedConversation.contact_id);
                                    }
                                }}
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

            <Dialog
                open={pendingDecision !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPendingDecision(null);
                        setDecisionReason('');
                    }
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            {pendingDecision?.type === 'resolve' || pendingDecision?.type === 'bulk-resolve'
                                ? 'Resolver conversación'
                                : 'Reasignar conversación'}
                        </DialogTitle>
                        <DialogDescription>
                            {pendingDecision?.type === 'resolve' || pendingDecision?.type === 'bulk-resolve'
                                ? 'El motivo quedará registrado en el historial del chat.'
                                : 'Indica el motivo para que el equipo tenga contexto del traspaso.'}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2">
                        <Label htmlFor="conversation-action-reason">Motivo *</Label>
                        <Textarea
                            id="conversation-action-reason"
                            value={decisionReason}
                            onChange={(event) => setDecisionReason(event.target.value)}
                            rows={3}
                            maxLength={1000}
                            autoFocus
                            placeholder={pendingDecision?.type === 'resolve' || pendingDecision?.type === 'bulk-resolve'
                                ? 'Ej.: Solicitud resuelta y confirmada por el cliente'
                                : 'Ej.: Cambio de turno o especialidad requerida'}
                        />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setPendingDecision(null)}>Cancelar</Button>
                        <Button type="button" onClick={handleConfirmDecision} disabled={!decisionReason.trim()}>
                            {pendingDecision?.type === 'resolve' || pendingDecision?.type === 'bulk-resolve'
                                ? 'Resolver chat'
                                : 'Confirmar reasignación'}
                        </Button>
                    </DialogFooter>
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
                        onSlaConfigChanged={setSlaConfigState}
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
