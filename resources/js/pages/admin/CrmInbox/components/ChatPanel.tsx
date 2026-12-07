import {
    AlertCircle,
    ArrowLeft,
    Bot,
    CalendarClock,
    Check,
    CheckCheck,
    ChevronDown,
    ChevronUp,
    Clock,
    Download,
    ExternalLink,
    Eye,
    FileText,
    Forward,
    History,
    Loader2,
    MapPin,
    MessageSquare,
    MessageSquarePlus,
    Mic,
    PanelRightClose,
    PanelRightOpen,
    Paperclip,
    PauseCircle,
    Reply,
    RefreshCw,
    Search,
    Send,
    SmilePlus,
    StickyNote,
    Tag as TagIcon,
    Trash2,
    Upload,
    Wrench,
    X,
    Zap,
} from 'lucide-react';
import React, { useEffect, useMemo, useRef, useState } from 'react';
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
    ConversationStatus,
    CrmAgent,
    CrmConversation,
    CrmMessage,
    CrmMessageReaction,
    CrmPresenceMember,
    CrmQuickReply,
    CrmReplyPreview,
    CrmScheduledMessage,
    CrmSucursal,
    CrmTag,
    FixSaleWhatsAppTemplate,
    WorkflowStatus,
} from '../types';
import {
    formatDateSeparator,
    formatPhoneDisplay,
    formatScheduledDateTime,
    getAvatarClasses,
    getDateKey,
    getInitials,
    renderWhatsAppFormattedText,
    stripWhatsAppMarkdown,
} from '../utils';

interface ChatPanelProps {
    conversation: CrmConversation | null;
    conversations?: CrmConversation[];
    messages: CrmMessage[];
    agents: CrmAgent[];
    sucursales?: CrmSucursal[];
    tags: CrmTag[];
    quickReplies: CrmQuickReply[];
    whatsappTemplates?: FixSaleWhatsAppTemplate[];
    externalDraft?: string | null;
    onExternalDraftConsumed?: () => void;
    loadingMessages: boolean;
    sending: boolean;
    showContextPanel?: boolean;
    onToggleContextPanel?: () => void;
    onBack?: () => void;
    onOpenNewChat?: () => void;
    otherViewers?: CrmPresenceMember[];
    typingAgents?: CrmPresenceMember[];
    onNotifyTyping?: () => void;
    scheduledMessages?: CrmScheduledMessage[];
    onScheduleMessage?: (payload: {
        body: string;
        scheduledFor: string;
        replyToMessageId?: number | null;
    }) => Promise<boolean>;
    onCancelScheduledMessage?: (id: number) => Promise<void>;
    onRetryScheduledMessage?: (id: number) => Promise<void>;
    onReactToMessage?: (messageId: number, emoji: string) => Promise<void>;
    onForwardMessage?: (
        messageId: number,
        target: { targetConversationId?: number; phone?: string; sucursalId?: number | null },
    ) => Promise<boolean>;
    onSendLocation?: (sucursalId?: number | null) => Promise<boolean>;
    onRetryMessage?: (messageId: number) => Promise<void>;
    onSendMessage: (payload: {
        body: string;
        isInternalNote: boolean;
        file: File | null;
        isPtt?: boolean;
        audioDuration?: number;
        replyToMessageId?: number | null;
    }) => Promise<boolean>;
    onUpdateConversation: (payload: {
        status?: ConversationStatus;
        workflow_status?: WorkflowStatus;
        assigned_user_id?: number | null;
        resolution_reason?: string;
        assignment_reason?: string;
        tag_ids?: number[];
        bot_paused?: boolean;
    }) => Promise<void>;
}

const QUICK_REACTIONS = ['👍', '❤️', '✅', '🙏', '🔥'];

const ACCEPTED_DROP_PREFIXES = ['image/', 'audio/', 'application/pdf'];
const ACCEPTED_DROP_EXTS = ['.doc', '.docx', '.xls', '.xlsx', '.pdf', '.png', '.jpg', '.jpeg', '.webp', '.gif', '.ogg', '.mp3', '.m4a', '.wav'];

function isAcceptedChatFile(file: File): boolean {
    if (ACCEPTED_DROP_PREFIXES.some((prefix) => file.type.startsWith(prefix))) {
        return true;
    }

    const lowerName = file.name.toLowerCase();

    return ACCEPTED_DROP_EXTS.some((ext) => lowerName.endsWith(ext));
}

function summarizeReactions(reactions: CrmMessageReaction[]): {
    emoji: string;
    count: number;
    names: string[];
    includesAgent: boolean;
}[] {
    const map = new Map<string, { emoji: string; count: number; names: string[]; includesAgent: boolean }>();

    reactions.forEach((item) => {
        if (!item?.emoji) {
            return;
        }

        const current = map.get(item.emoji) ?? {
            emoji: item.emoji,
            count: 0,
            names: [],
            includesAgent: false,
        };

        current.count += 1;

        if (item.name) {
            current.names.push(item.name);
        }

        if (item.by === 'agent') {
            current.includesAgent = true;
        }

        map.set(item.emoji, current);
    });

    return Array.from(map.values());
}

const STATUS_DOT: Record<WorkflowStatus, string> = {
    new: 'bg-sky-500',
    in_progress: 'bg-emerald-500',
    waiting_customer: 'bg-amber-500',
    waiting_internal: 'bg-violet-500',
    resolved: 'bg-slate-400',
};

const WORKFLOW_STATUS_LABELS: Record<WorkflowStatus, string> = {
    new: 'Nuevo',
    in_progress: 'En atención',
    waiting_customer: 'Esperando al cliente',
    waiting_internal: 'Esperando internamente',
    resolved: 'Resuelto',
};

function MessageStatusTicks({ status }: { status: CrmMessage['status'] }) {
    if (status === 'queued') {
        return <Clock className="size-3.5 text-emerald-100/75" />;
    }

    if (status === 'failed') {
        return <AlertCircle className="size-3.5 text-rose-300" />;
    }

    if (status === 'delivered') {
        return <CheckCheck className="size-3.5 text-emerald-100/85" />;
    }

    if (status === 'read') {
        return <CheckCheck className="size-3.5 text-sky-300" />;
    }

    return <Check className="size-3.5 text-emerald-100/85" />;
}

function formatFileSize(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }

    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function formatDuration(seconds: number): string {
    const safe = Math.max(0, Math.floor(seconds));
    const mins = Math.floor(safe / 60);
    const secs = safe % 60;

    return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
}

function formatReplySnippet(reply: CrmReplyPreview | CrmMessage): string {
    if (reply.body?.trim()) {
        return stripWhatsAppMarkdown(reply.body).slice(0, 120);
    }

    if (reply.message_type === 'image') {
        return 'Imagen adjunta';
    }

    if (reply.message_type === 'audio') {
        return 'Nota de voz';
    }

    if (reply.message_type === 'location') {
        return 'Ubicación compartida';
    }

    if (reply.message_type === 'document') {
        return reply.media_filename ? `Documento: ${reply.media_filename}` : 'Documento adjunto';
    }

    return 'Mensaje';
}

function toLocalDateTimeInput(date: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

export default function ChatPanel({
    conversation,
    conversations = [],
    messages,
    agents,
    sucursales = [],
    tags,
    quickReplies,
    whatsappTemplates = [],
    externalDraft,
    onExternalDraftConsumed,
    loadingMessages,
    sending,
    showContextPanel = true,
    onToggleContextPanel,
    onBack,
    onOpenNewChat,
    otherViewers = [],
    typingAgents = [],
    onNotifyTyping,
    scheduledMessages = [],
    onScheduleMessage,
    onCancelScheduledMessage,
    onRetryScheduledMessage,
    onReactToMessage,
    onForwardMessage,
    onSendLocation,
    onRetryMessage,
    onSendMessage,
    onUpdateConversation,
}: ChatPanelProps) {
    const [body, setBody] = useState('');
    const [isInternalNote, setIsInternalNote] = useState(false);
    const [selectedFile, setSelectedFile] = useState<File | null>(null);
    const [selectedFilePreviewUrl, setSelectedFilePreviewUrl] = useState<string | null>(null);
    const [previewImageUrl, setPreviewImageUrl] = useState<string | null>(null);
    const [appliedExternalDraft, setAppliedExternalDraft] = useState<string | null>(null);
    const [nowMs, setNowMs] = useState<number>(() => Date.now());
    const [isRecording, setIsRecording] = useState(false);
    const [recordingSeconds, setRecordingSeconds] = useState(0);
    const [recordingError, setRecordingError] = useState<string | null>(null);
    const [replyingTo, setReplyingTo] = useState<CrmMessage | null>(null);
    const [scheduleOpen, setScheduleOpen] = useState(false);
    const [scheduleDateTime, setScheduleDateTime] = useState('');
    const [scheduling, setScheduling] = useState(false);
    const [scheduledExpanded, setScheduledExpanded] = useState(false);
    const [isDraggingFile, setIsDraggingFile] = useState(false);
    const [openReactionMsgId, setOpenReactionMsgId] = useState<number | null>(null);
    const [forwardingMessage, setForwardingMessage] = useState<CrmMessage | null>(null);
    const [forwardSearch, setForwardSearch] = useState('');
    const [forwardPhone, setForwardPhone] = useState('');
    const [forwardingBusy, setForwardingBusy] = useState(false);
    const [sendingLocation, setSendingLocation] = useState(false);
    const [retryingMessageId, setRetryingMessageId] = useState<number | null>(null);
    const [prevConvId, setPrevConvId] = useState<number | null>(conversation?.id ?? null);

    const fileInputRef = useRef<HTMLInputElement | null>(null);
    const textareaRef = useRef<HTMLTextAreaElement | null>(null);
    const endOfMessagesRef = useRef<HTMLDivElement | null>(null);
    const mediaRecorderRef = useRef<MediaRecorder | null>(null);
    const mediaStreamRef = useRef<MediaStream | null>(null);
    const audioChunksRef = useRef<Blob[]>([]);
    const recordingTimerRef = useRef<number | null>(null);
    const recordingSecondsRef = useRef<number>(0);
    const cancelRecordingRef = useRef<boolean>(false);
    const dragDepthRef = useRef<number>(0);
    const previewUrlRef = useRef<string | null>(null);

    const attachSelectedFile = (file: File | null) => {
        if (previewUrlRef.current) {
            URL.revokeObjectURL(previewUrlRef.current);
            previewUrlRef.current = null;
        }

        if (file && file.type.startsWith('image/')) {
            const url = URL.createObjectURL(file);
            previewUrlRef.current = url;
            setSelectedFilePreviewUrl(url);
        } else {
            setSelectedFilePreviewUrl(null);
        }

        setSelectedFile(file);

        if (file) {
            setIsInternalNote(false);
        }
    };

    const canRecordAudio =
        typeof window !== 'undefined' &&
        Boolean(navigator.mediaDevices?.getUserMedia) &&
        typeof MediaRecorder !== 'undefined';

    const cleanupAudioResources = () => {
        if (recordingTimerRef.current !== null) {
            window.clearInterval(recordingTimerRef.current);
            recordingTimerRef.current = null;
        }

        if (mediaStreamRef.current) {
            mediaStreamRef.current.getTracks().forEach((track) => track.stop());
            mediaStreamRef.current = null;
        }

        mediaRecorderRef.current = null;
        setIsRecording(false);
        setRecordingSeconds(0);
        recordingSecondsRef.current = 0;
    };

    useEffect(() => {
        return () => {
            cancelRecordingRef.current = true;
            cleanupAudioResources();

            if (previewUrlRef.current) {
                URL.revokeObjectURL(previewUrlRef.current);
                previewUrlRef.current = null;
            }
        };
    }, []);

    const currentConvId = conversation?.id ?? null;

    if (currentConvId !== prevConvId) {
        setPrevConvId(currentConvId);
        setReplyingTo(null);
        setScheduleOpen(false);
        setScheduledExpanded(false);
    }

    if (externalDraft && externalDraft !== appliedExternalDraft) {
        setAppliedExternalDraft(externalDraft);
        setIsInternalNote(false);
        setBody(externalDraft);
    } else if (!externalDraft && appliedExternalDraft !== null) {
        setAppliedExternalDraft(null);
    }

    useEffect(() => {
        const timer = window.setInterval(() => {
            setNowMs(Date.now());
        }, 30000);

        return () => window.clearInterval(timer);
    }, []);

    useEffect(() => {
        endOfMessagesRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [messages.length, conversation?.id]);

    useEffect(() => {
        if (externalDraft) {
            onExternalDraftConsumed?.();
            requestAnimationFrame(() => {
                textareaRef.current?.focus();
            });
        }
    }, [externalDraft, onExternalDraftConsumed]);

    const combinedTemplates = useMemo(() => {
        const quick = quickReplies.map((qr) => ({
            key: `qr-${qr.id}`,
            shortcut: qr.shortcut,
            title: qr.title,
            body: qr.body,
            source: 'Respuesta rápida' as const,
        }));
        const tpl = whatsappTemplates.map((wt) => ({
            key: `wt-${wt.id}`,
            shortcut: `/${wt.nombre.toLowerCase().replace(/\s+/g, '_')}`,
            title: wt.nombre,
            body: wt.contenido,
            source: 'Plantilla FixSale' as const,
        }));

        return [...quick, ...tpl];
    }, [quickReplies, whatsappTemplates]);

    const quickReplyMatches = useMemo(() => {
        if (!body.startsWith('/') || isInternalNote) {
            return [];
        }

        const term = body.slice(1).toLowerCase();

        return combinedTemplates
            .filter(
                (item) =>
                    item.shortcut.toLowerCase().includes(term) ||
                    item.title.toLowerCase().includes(term),
            )
            .slice(0, 8);
    }, [body, isInternalNote, combinedTemplates]);

    const startVoiceRecording = async () => {
        if (!canRecordAudio || isRecording || sending || !conversation) {
            return;
        }

        setRecordingError(null);
        cancelRecordingRef.current = false;

        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            const preferredTypes = [
                'audio/ogg;codecs=opus',
                'audio/mp4',
                'audio/webm;codecs=opus',
                'audio/webm',
            ];
            const selectedMime = preferredTypes.find((t) => MediaRecorder.isTypeSupported(t)) ?? '';
            const recorder = selectedMime
                ? new MediaRecorder(stream, { mimeType: selectedMime })
                : new MediaRecorder(stream);

            audioChunksRef.current = [];
            mediaStreamRef.current = stream;
            mediaRecorderRef.current = recorder;

            recorder.ondataavailable = (ev) => {
                if (ev.data && ev.data.size > 0) {
                    audioChunksRef.current.push(ev.data);
                }
            };

            recorder.onstop = async () => {
                const wasCancelled = cancelRecordingRef.current;
                const durationSec = Math.max(1, recordingSecondsRef.current);
                const mime = recorder.mimeType || selectedMime || 'audio/webm';
                const chunks = [...audioChunksRef.current];

                cleanupAudioResources();

                if (wasCancelled || chunks.length === 0) {
                    return;
                }

                const ext = mime.includes('ogg')
                    ? 'ogg'
                    : mime.includes('mp4')
                      ? 'm4a'
                      : 'webm';
                const blob = new Blob(chunks, { type: mime });
                const audioFile = new File([blob], `nota_voz_${Date.now()}.${ext}`, {
                    type: mime,
                });

                await onSendMessage({
                    body: '',
                    isInternalNote: false,
                    file: audioFile,
                    isPtt: true,
                    audioDuration: durationSec,
                });
            };

            recorder.start(250);
            setIsRecording(true);
            setRecordingSeconds(0);
            recordingSecondsRef.current = 0;

            recordingTimerRef.current = window.setInterval(() => {
                recordingSecondsRef.current += 1;
                setRecordingSeconds(recordingSecondsRef.current);
            }, 1000);
        } catch {
            cleanupAudioResources();
            setRecordingError('No se pudo acceder al micrófono. Verifica los permisos del navegador.');
        }
    };

    const stopVoiceRecording = (cancel: boolean) => {
        cancelRecordingRef.current = cancel;

        if (mediaRecorderRef.current && mediaRecorderRef.current.state !== 'inactive') {
            mediaRecorderRef.current.stop();
        } else {
            cleanupAudioResources();
        }
    };

    const handleSubmit = async (e?: React.FormEvent) => {
        if (e) {
            e.preventDefault();
        }

        if (!conversation || sending) {
            return;
        }

        if (!body.trim() && !selectedFile) {
            return;
        }

        const ok = await onSendMessage({
            body: body.trim(),
            isInternalNote,
            file: selectedFile,
            replyToMessageId: !isInternalNote ? (replyingTo?.id ?? null) : null,
        });

        if (ok) {
            setBody('');
            attachSelectedFile(null);
            setReplyingTo(null);

            if (fileInputRef.current) {
                fileInputRef.current.value = '';
            }
        }
    };

    const handlePaste = (e: React.ClipboardEvent<HTMLTextAreaElement>) => {
        const items = Array.from(e.clipboardData?.items ?? []);
        const fileItem = items.find((item) => item.kind === 'file');
        const directFile = fileItem?.getAsFile() ?? e.clipboardData?.files?.[0] ?? null;

        if (!directFile || !isAcceptedChatFile(directFile)) {
            return;
        }

        e.preventDefault();

        const ext = directFile.type.includes('png')
            ? 'png'
            : directFile.type.includes('jpeg') || directFile.type.includes('jpg')
              ? 'jpg'
              : directFile.type.includes('webp')
                ? 'webp'
                : 'bin';
        const namedFile =
            directFile.name && directFile.name !== 'image.png'
                ? directFile
                : new File([directFile], `captura_${Date.now()}.${ext}`, {
                      type: directFile.type || 'image/png',
                  });

        attachSelectedFile(namedFile);
    };

    const handleDragEnter = (e: React.DragEvent<HTMLDivElement>) => {
        if (!e.dataTransfer?.types?.includes('Files')) {
            return;
        }

        e.preventDefault();
        dragDepthRef.current += 1;
        setIsDraggingFile(true);
    };

    const handleDragOver = (e: React.DragEvent<HTMLDivElement>) => {
        if (!e.dataTransfer?.types?.includes('Files')) {
            return;
        }

        e.preventDefault();
    };

    const handleDragLeave = (e: React.DragEvent<HTMLDivElement>) => {
        if (!e.dataTransfer?.types?.includes('Files')) {
            return;
        }

        e.preventDefault();
        dragDepthRef.current = Math.max(0, dragDepthRef.current - 1);

        if (dragDepthRef.current === 0) {
            setIsDraggingFile(false);
        }
    };

    const handleDrop = (e: React.DragEvent<HTMLDivElement>) => {
        e.preventDefault();
        dragDepthRef.current = 0;
        setIsDraggingFile(false);

        const dropped = e.dataTransfer?.files?.[0] ?? null;

        if (!dropped || !isAcceptedChatFile(dropped)) {
            return;
        }

        attachSelectedFile(dropped);
        requestAnimationFrame(() => {
            textareaRef.current?.focus();
        });
    };

    const handleQuickLocationSend = async (branchId?: number | null) => {
        if (!onSendLocation || sendingLocation) {
            return;
        }

        setSendingLocation(true);

        try {
            await onSendLocation(branchId);
        } finally {
            setSendingLocation(false);
        }
    };

    const handleForwardSubmit = async (target: {
        targetConversationId?: number;
        phone?: string;
        sucursalId?: number | null;
    }) => {
        if (!forwardingMessage || !onForwardMessage || forwardingBusy) {
            return;
        }

        setForwardingBusy(true);

        try {
            const ok = await onForwardMessage(forwardingMessage.id, target);

            if (ok) {
                setForwardingMessage(null);
                setForwardSearch('');
                setForwardPhone('');
            }
        } finally {
            setForwardingBusy(false);
        }
    };

    const applySchedulePreset = (preset: '1h' | 'tomorrow9' | 'monday9') => {
        const now = new Date();

        if (preset === '1h') {
            const target = new Date(now.getTime() + 60 * 60 * 1000);
            setScheduleDateTime(toLocalDateTimeInput(target));

            return;
        }

        if (preset === 'tomorrow9') {
            const target = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1, 9, 0, 0);
            setScheduleDateTime(toLocalDateTimeInput(target));

            return;
        }

        const dayOfWeek = now.getDay();
        const daysUntilMonday = dayOfWeek === 1 ? 7 : (8 - dayOfWeek) % 7 || 7;
        const target = new Date(
            now.getFullYear(),
            now.getMonth(),
            now.getDate() + daysUntilMonday,
            9,
            0,
            0,
        );
        setScheduleDateTime(toLocalDateTimeInput(target));
    };

    const handleScheduleSubmit = async () => {
        if (!conversation || !onScheduleMessage || scheduling || !body.trim() || !scheduleDateTime) {
            return;
        }

        const parsed = new Date(scheduleDateTime);

        if (Number.isNaN(parsed.getTime()) || parsed.getTime() <= Date.now()) {
            return;
        }

        setScheduling(true);

        try {
            const ok = await onScheduleMessage({
                body: body.trim(),
                scheduledFor: parsed.toISOString(),
                replyToMessageId: replyingTo?.id ?? null,
            });

            if (ok) {
                setBody('');
                setReplyingTo(null);
                setScheduleOpen(false);
                setScheduledExpanded(true);
            }
        } finally {
            setScheduling(false);
        }
    };

    const handleKeyDown = (e: React.KeyboardEvent<HTMLTextAreaElement>) => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            handleSubmit();
        }
    };

    if (!conversation) {
        return (
            <div className="flex h-full flex-col items-center justify-center gap-4 bg-muted/20 p-8 text-center">
                <div className="flex size-14 items-center justify-center rounded-2xl bg-emerald-500/12 text-emerald-600 ring-1 ring-emerald-500/20 dark:text-emerald-400">
                    <MessageSquare className="size-7" />
                </div>
                <div className="max-w-sm space-y-1.5">
                    <h3 className="text-base font-semibold text-foreground">
                        Selecciona una conversación
                    </h3>
                    <p className="text-xs leading-relaxed text-muted-foreground">
                        Elige un chat de la bandeja izquierda para responder por WhatsApp, dejar notas internas o consultar órdenes de FixSale.
                    </p>
                </div>
                {onOpenNewChat && (
                    <Button
                        type="button"
                        size="sm"
                        className="mt-1 gap-1.5"
                        onClick={onOpenNewChat}
                    >
                        <MessageSquarePlus className="size-4" />
                        Iniciar nuevo chat
                    </Button>
                )}
            </div>
        );
    }

    const activeTagIds = conversation.tags?.map((t) => t.id) ?? [];
    const isBotPaused = Boolean(
        conversation.bot_paused ||
            (conversation.bot_paused_until &&
                new Date(conversation.bot_paused_until).getTime() > nowMs),
    );
    const contactDisplayName =
        conversation.contact?.name || formatPhoneDisplay(conversation.contact?.phone);
    const avatarSeed = String(
        conversation.contact?.phone || conversation.contact?.name || conversation.id,
    );

    const toggleTag = (tagId: number) => {
        const nextIds = activeTagIds.includes(tagId)
            ? activeTagIds.filter((id) => id !== tagId)
            : [...activeTagIds, tagId];

        onUpdateConversation({ tag_ids: nextIds });
    };

    const defaultLocationSucursal =
        sucursales.find((s) => s.id === conversation.sucursal_id) ?? sucursales[0] ?? null;

    const forwardCandidates = conversations.filter((c) => {
        if (c.id === conversation.id) {
            return false;
        }

        const term = forwardSearch.trim().toLowerCase();

        if (!term) {
            return true;
        }

        const cName = (c.contact?.name ?? '').toLowerCase();
        const cPhone = (c.contact?.phone ?? '').toLowerCase();

        return cName.includes(term) || cPhone.includes(term);
    });

    return (
        <div
            className="relative flex h-full min-w-0 flex-col bg-background"
            onDragEnter={handleDragEnter}
            onDragOver={handleDragOver}
            onDragLeave={handleDragLeave}
            onDrop={handleDrop}
        >
            {isDraggingFile && (
                <div className="pointer-events-none absolute inset-0 z-30 flex items-center justify-center bg-background/80 p-6 backdrop-blur-xs">
                    <div className="flex flex-col items-center gap-2 rounded-2xl border-2 border-dashed border-emerald-500 bg-card/95 px-8 py-7 text-center shadow-lg">
                        <div className="flex size-12 items-center justify-center rounded-full bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                            <Upload className="size-6" />
                        </div>
                        <p className="text-sm font-semibold text-foreground">
                            Suelta el archivo para enviarlo al chat
                        </p>
                        <p className="text-xs text-muted-foreground">
                            Imágenes, capturas, PDF, audio o documentos Office
                        </p>
                    </div>
                </div>
            )}
            {/* Cabecera limpia y ordenada */}
            <header className="flex flex-wrap items-center justify-between gap-3 border-b bg-card px-4 py-2.5">
                <div className="flex min-w-0 items-center gap-3">
                    {onBack && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="size-8 shrink-0 md:hidden"
                            onClick={onBack}
                            aria-label="Volver a conversaciones"
                        >
                            <ArrowLeft className="size-4" />
                        </Button>
                    )}

                    <div
                        className={cn(
                            'flex size-9 shrink-0 items-center justify-center rounded-full text-xs font-semibold ring-1',
                            getAvatarClasses(avatarSeed),
                        )}
                    >
                        {getInitials(conversation.contact?.name, conversation.contact?.phone)}
                    </div>

                    <div className="min-w-0">
                        <h3 className="truncate text-sm font-semibold leading-tight text-foreground">
                            {contactDisplayName}
                        </h3>
                        <p className="truncate text-xs text-muted-foreground">
                            {formatPhoneDisplay(conversation.contact?.phone)}
                            {conversation.sucursal?.nombre
                                ? ` · ${conversation.sucursal.nombre}`
                                : ''}
                        </p>
                    </div>
                </div>

                {/* Controles bien espaciados */}
                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => onUpdateConversation({ bot_paused: !isBotPaused })}
                        className={cn(
                            'h-8 gap-1.5 px-2.5 text-xs font-medium',
                            isBotPaused
                                ? 'border-amber-500/45 bg-amber-500/10 text-amber-700 hover:bg-amber-500/20 dark:text-amber-300'
                                : 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 hover:bg-emerald-500/20 dark:text-emerald-300',
                        )}
                        title={
                            isBotPaused
                                ? 'Bot pausado en este chat. Haz clic para reactivarlo.'
                                : 'Bot activo en este chat. Haz clic para pausarlo.'
                        }
                    >
                        {isBotPaused ? (
                            <>
                                <PauseCircle className="size-3.5" />
                                <span>Bot pausado</span>
                            </>
                        ) : (
                            <>
                                <Bot className="size-3.5" />
                                <span>Bot activo</span>
                            </>
                        )}
                    </Button>

                    <Select
                        value={
                            conversation.assigned_user_id
                                ? String(conversation.assigned_user_id)
                                : 'unassigned'
                        }
                        onValueChange={(v) =>
                            onUpdateConversation({
                                assigned_user_id: v === 'unassigned' ? null : Number(v),
                            })
                        }
                    >
                        <SelectTrigger className="h-8 w-[148px] text-xs">
                            <SelectValue placeholder="Asignar agente" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="unassigned">Sin asignar</SelectItem>
                            {agents.map((ag) => (
                                <SelectItem
                                    key={ag.id}
                                    value={String(ag.id)}
                                    disabled={
                                        ag.id !== conversation.assigned_user_id
                                        && (ag.availability === 'unavailable' || ag.open_conversations >= ag.max_open_conversations)
                                    }
                                >
                                    {ag.name} · {ag.open_conversations}/{ag.max_open_conversations}
                                    {ag.availability === 'unavailable' ? ' · No disponible' : ''}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Select
                        value={conversation.workflow_status ?? (conversation.status === 'resolved' ? 'resolved' : 'new')}
                        onValueChange={(v) =>
                            onUpdateConversation({ workflow_status: v as WorkflowStatus })
                        }
                    >
                        <SelectTrigger className="h-8 w-[118px] text-xs">
                            <span className="flex items-center gap-1.5">
                                <span
                                    className={cn(
                                        'size-2 shrink-0 rounded-full',
                                        STATUS_DOT[conversation.workflow_status ?? 'new'],
                                    )}
                                />
                                <span>{WORKFLOW_STATUS_LABELS[conversation.workflow_status ?? 'new']}</span>
                            </span>
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="new">Nuevo</SelectItem>
                            <SelectItem value="in_progress">En atención</SelectItem>
                            <SelectItem value="waiting_customer">Esperando al cliente</SelectItem>
                            <SelectItem value="waiting_internal">Esperando internamente</SelectItem>
                            <SelectItem value="resolved">Resuelto</SelectItem>
                        </SelectContent>
                    </Select>

                    <Popover>
                        <PopoverTrigger asChild>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-8 gap-1.5 px-2.5 text-xs"
                                title="Asignar etiquetas a esta conversación"
                            >
                                <TagIcon className="size-3.5" />
                                <span>{activeTagIds.length}</span>
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent align="end" className="w-60 space-y-1.5 p-2.5">
                            <p className="px-1.5 pb-1 text-xs font-semibold">
                                Etiquetas de la conversación
                            </p>
                            {tags.length === 0 ? (
                                <p className="px-1.5 py-2 text-xs text-muted-foreground">
                                    Crea etiquetas desde la pestaña Herramientas en el panel derecho.
                                </p>
                            ) : (
                                tags.map((tag) => {
                                    const checked = activeTagIds.includes(tag.id);

                                    return (
                                        <button
                                            key={tag.id}
                                            type="button"
                                            onClick={() => toggleTag(tag.id)}
                                            className={cn(
                                                'flex w-full items-center justify-between rounded-md px-2 py-1.5 text-xs transition-colors hover:bg-muted',
                                                checked && 'bg-muted font-medium',
                                            )}
                                        >
                                            <span className="flex items-center gap-2">
                                                <span
                                                    className="size-2.5 rounded-full"
                                                    style={{ backgroundColor: tag.color }}
                                                />
                                                {tag.name}
                                            </span>
                                            {checked && <Check className="size-3.5 text-emerald-500" />}
                                        </button>
                                    );
                                })
                            )}
                        </PopoverContent>
                    </Popover>

                    {onToggleContextPanel && (
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            className="hidden h-8 w-8 lg:inline-flex"
                            onClick={onToggleContextPanel}
                            title={
                                showContextPanel
                                    ? 'Ocultar panel de contexto'
                                    : 'Mostrar panel de contexto'
                            }
                        >
                            {showContextPanel ? (
                                <PanelRightClose className="size-4" />
                            ) : (
                                <PanelRightOpen className="size-4" />
                            )}
                        </Button>
                    )}
                </div>
            </header>

            {/* Indicador de presencia en vivo (solo visible si otro agente está viendo o escribiendo) */}
            {(otherViewers.length > 0 || typingAgents.length > 0) && (
                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-sky-500/20 bg-sky-500/10 px-4 py-1.5 text-xs text-sky-800 dark:text-sky-200">
                    <div className="flex items-center gap-2">
                        <span className="relative flex size-2 shrink-0">
                            <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-sky-500 opacity-75" />
                            <span className="relative inline-flex size-2 rounded-full bg-sky-500" />
                        </span>
                        <Eye className="size-3.5 shrink-0" />
                        <span>
                            {typingAgents.length > 0 ? (
                                <>
                                    <strong>{typingAgents.map((a) => a.name).join(', ')}</strong>{' '}
                                    {typingAgents.length === 1
                                        ? 'está escribiendo una respuesta...'
                                        : 'están escribiendo una respuesta...'}
                                </>
                            ) : (
                                <>
                                    <strong>{otherViewers.map((v) => v.name).join(', ')}</strong>{' '}
                                    {otherViewers.length === 1
                                        ? 'también está viendo este chat'
                                        : 'también están viendo este chat'}
                                </>
                            )}
                        </span>
                    </div>
                    <span className="text-[11px] opacity-80">Evita respuestas duplicadas</span>
                </div>
            )}

            {/* Historial de mensajes */}
            <div className="custom-scrollbar min-h-0 flex-1 space-y-3 overflow-y-auto bg-muted/25 px-5 py-4 dark:bg-zinc-950/60">
                {loadingMessages ? (
                    <div className="flex h-full items-center justify-center gap-2 text-xs text-muted-foreground">
                        <Loader2 className="size-4 animate-spin" />
                        Cargando mensajes...
                    </div>
                ) : messages.length === 0 ? (
                    <div className="flex h-full flex-col items-center justify-center gap-2 text-center text-xs text-muted-foreground">
                        <MessageSquare className="size-7 opacity-40" />
                        <p>Aún no hay mensajes en esta conversación.</p>
                    </div>
                ) : (
                    messages.map((msg, index) => {
                        const isSystemEvent =
                            msg.direction === 'system' || msg.message_type === 'system_event';
                        const isNote = msg.direction === 'internal_note';
                        const isOutbound = msg.direction === 'outbound';
                        const hasSuccessfulRetry = messages.some((candidate) =>
                            candidate.metadata?.retry_of_message_id === msg.id && candidate.status !== 'failed',
                        );
                        const mediaSrc =
                            msg.media_url ||
                            ((msg.metadata?.media_url_external as string | undefined) ?? null);
                        const timeLabel = new Date(msg.created_at).toLocaleTimeString([], {
                            hour: '2-digit',
                            minute: '2-digit',
                        });

                        const currentDateKey = getDateKey(msg.created_at);
                        const prevDateKey =
                            index > 0 ? getDateKey(messages[index - 1].created_at) : null;
                        const showDateDivider = currentDateKey !== '' && currentDateKey !== prevDateKey;
                        const hasMedia =
                            Boolean(mediaSrc) &&
                            (msg.message_type === 'image' ||
                                msg.message_type === 'audio' ||
                                msg.message_type === 'document');
                        const locationMeta =
                            msg.message_type === 'location' &&
                            msg.metadata?.location &&
                            typeof msg.metadata.location === 'object'
                                ? (msg.metadata.location as {
                                      name?: string;
                                      address?: string;
                                      maps_url?: string;
                                  })
                                : null;
                        const rawReactions = Array.isArray(msg.metadata?.reactions)
                            ? (msg.metadata.reactions as CrmMessageReaction[])
                            : [];
                        const reactionBadges = summarizeReactions(rawReactions);
                        const hasVisibleContent =
                            Boolean(msg.body?.trim()) || hasMedia || Boolean(locationMeta);

                        if (isSystemEvent) {
                            return (
                                <React.Fragment key={msg.id}>
                                    {showDateDivider && (
                                        <div className="flex justify-center py-2">
                                            <span className="rounded-full border bg-card/90 px-3 py-0.5 text-[11px] font-medium text-muted-foreground shadow-xs">
                                                {formatDateSeparator(msg.created_at)}
                                            </span>
                                        </div>
                                    )}
                                    <div className="flex justify-center py-1">
                                        <span className="inline-flex items-center gap-1.5 rounded-full border border-border/60 bg-muted/55 px-3 py-0.5 text-[11px] text-muted-foreground">
                                            <History className="size-3 shrink-0 opacity-75" />
                                            <span>{msg.body}</span>
                                            <span className="opacity-65 tabular-nums">
                                                · {timeLabel}
                                            </span>
                                        </span>
                                    </div>
                                </React.Fragment>
                            );
                        }

                        const renderHoverTools = () => (
                            <div className="mb-1 flex shrink-0 items-center gap-0.5 rounded-full border border-border/60 bg-card/95 px-1 py-0.5 opacity-0 shadow-xs transition-opacity group-hover:opacity-100 focus-within:opacity-100">
                                <button
                                    type="button"
                                    onClick={() => {
                                        setReplyingTo(msg);
                                        setIsInternalNote(false);
                                        textareaRef.current?.focus();
                                    }}
                                    className="rounded-full p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                    title="Responder citando este mensaje"
                                    aria-label="Responder citando este mensaje"
                                >
                                    <Reply className="size-3.5" />
                                </button>
                                {onForwardMessage && (
                                    <button
                                        type="button"
                                        onClick={() => setForwardingMessage(msg)}
                                        className="rounded-full p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                        title="Reenviar este mensaje"
                                        aria-label="Reenviar este mensaje"
                                    >
                                        <Forward className="size-3.5" />
                                    </button>
                                )}
                                {onReactToMessage && (
                                    <Popover
                                        open={openReactionMsgId === msg.id}
                                        onOpenChange={(open) =>
                                            setOpenReactionMsgId(open ? msg.id : null)
                                        }
                                    >
                                        <PopoverTrigger asChild>
                                            <button
                                                type="button"
                                                className="rounded-full p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                                title="Reaccionar con emoji"
                                                aria-label="Reaccionar con emoji"
                                            >
                                                <SmilePlus className="size-3.5" />
                                            </button>
                                        </PopoverTrigger>
                                        <PopoverContent
                                            side="top"
                                            align="center"
                                            className="flex w-auto items-center gap-1 rounded-full p-1"
                                        >
                                            {QUICK_REACTIONS.map((emoji) => (
                                                <button
                                                    key={emoji}
                                                    type="button"
                                                    onClick={() => {
                                                        setOpenReactionMsgId(null);
                                                        void onReactToMessage(msg.id, emoji);
                                                    }}
                                                    className="flex size-8 items-center justify-center rounded-full text-base transition-transform hover:scale-115 hover:bg-muted"
                                                    aria-label={`Reaccionar ${emoji}`}
                                                >
                                                    {emoji}
                                                </button>
                                            ))}
                                        </PopoverContent>
                                    </Popover>
                                )}
                            </div>
                        );

                        return (
                            <React.Fragment key={msg.id}>
                                {showDateDivider && (
                                    <div className="flex justify-center py-2">
                                        <span className="rounded-full border bg-card/90 px-3 py-0.5 text-[11px] font-medium text-muted-foreground shadow-xs">
                                            {formatDateSeparator(msg.created_at)}
                                        </span>
                                    </div>
                                )}

                                <div
                                    className={cn(
                                        'group flex flex-col gap-1',
                                        isNote
                                            ? 'mx-auto w-full max-w-lg items-center'
                                            : isOutbound
                                              ? 'ml-auto max-w-[82%] items-end'
                                              : 'mr-auto max-w-[82%] items-start',
                                    )}
                                >
                                    <div
                                        className={cn(
                                            'flex items-end gap-1.5',
                                            isNote && 'w-full justify-center',
                                            isOutbound && 'justify-end',
                                        )}
                                    >
                                        {!isNote && isOutbound && renderHoverTools()}

                                        <div
                                            className={cn(
                                                'space-y-1.5 text-sm shadow-xs',
                                                isNote
                                                    ? 'w-full rounded-xl border border-amber-500/35 bg-amber-500/10 px-4 py-2.5 text-amber-950 dark:bg-amber-950/35 dark:text-amber-100'
                                                    : isOutbound
                                                      ? 'rounded-2xl rounded-tr-sm bg-emerald-600 px-3.5 py-2.5 text-white dark:border dark:border-emerald-700/60 dark:bg-emerald-900/95 dark:text-emerald-50'
                                                      : 'rounded-2xl rounded-tl-sm border border-border/80 bg-card px-3.5 py-2.5 text-foreground',
                                            )}
                                        >
                                            {isNote && (
                                                <div className="flex items-center gap-1.5 text-[11px] font-semibold text-amber-700 dark:text-amber-300">
                                                    <StickyNote className="size-3.5" />
                                                    <span>
                                                        Nota interna
                                                        {msg.sender?.name
                                                            ? ` · ${msg.sender.name}`
                                                            : ''}
                                                    </span>
                                                </div>
                                            )}

                                            {!isNote && Boolean(msg.metadata?.is_forwarded) && (
                                                <div
                                                    className={cn(
                                                        'flex items-center gap-1 text-[10px] italic',
                                                        isOutbound
                                                            ? 'text-emerald-100/80'
                                                            : 'text-muted-foreground',
                                                    )}
                                                >
                                                    <Forward className="size-3" />
                                                    <span>Reenviado</span>
                                                </div>
                                            )}

                                        {!isNote && isOutbound && Boolean(msg.metadata?.is_bot) && (
                                            <div className="flex items-center gap-1.5 text-[11px] font-medium text-emerald-100/90">
                                                <Bot className="size-3.5" />
                                                <span>Bot Automático</span>
                                            </div>
                                        )}

                                        {!isNote &&
                                            isOutbound &&
                                            Boolean(msg.metadata?.is_system_notification) && (
                                                <div className="flex items-center gap-1.5 text-[11px] font-medium text-emerald-100/90">
                                                    <Wrench className="size-3" />
                                                    <span>
                                                        Notificación FixSale
                                                        {msg.metadata?.numero_orden
                                                            ? ` · #${String(msg.metadata.numero_orden)}`
                                                            : ''}
                                                    </span>
                                                </div>
                                            )}

                                        {!isNote &&
                                            isOutbound &&
                                            !msg.metadata?.is_bot &&
                                            !msg.metadata?.is_system_notification &&
                                            msg.sender?.name && (
                                                <div className="text-[11px] font-medium text-emerald-100/90">
                                                    {msg.sender.name}
                                                </div>
                                            )}

                                        {!isNote && msg.reply_to && (
                                            <div
                                                className={cn(
                                                    'rounded-r-md border-l-2 px-2.5 py-1 text-xs',
                                                    isOutbound
                                                        ? 'border-emerald-200/80 bg-black/15 text-emerald-50/90'
                                                        : 'border-emerald-500/70 bg-muted/75 text-foreground/85',
                                                )}
                                            >
                                                <p className="text-[10px] font-semibold opacity-85">
                                                    {msg.reply_to.direction === 'outbound'
                                                        ? 'Respuesta anterior'
                                                        : contactDisplayName}
                                                </p>
                                                <p className="line-clamp-2 text-[11px] opacity-85">
                                                    {formatReplySnippet(msg.reply_to)}
                                                </p>
                                            </div>
                                        )}

                                        {msg.message_type === 'image' && mediaSrc && (
                                            <button
                                                type="button"
                                                onClick={() => setPreviewImageUrl(mediaSrc)}
                                                className="block overflow-hidden rounded-lg border border-black/15"
                                            >
                                                <img
                                                    src={mediaSrc}
                                                    alt={msg.media_filename || 'Imagen'}
                                                    className="max-h-64 w-auto object-cover"
                                                />
                                            </button>
                                        )}

                                        {msg.message_type === 'audio' && mediaSrc && (
                                            <div className="space-y-1">
                                                {Boolean(msg.metadata?.is_ptt) && (
                                                    <div
                                                        className={cn(
                                                            'flex items-center gap-1.5 text-[11px] font-medium',
                                                            isOutbound
                                                                ? 'text-emerald-100/90'
                                                                : 'text-muted-foreground',
                                                        )}
                                                    >
                                                        <Mic className="size-3" />
                                                        <span>
                                                            Nota de voz
                                                            {typeof msg.metadata?.audio_duration ===
                                                                'number' &&
                                                            msg.metadata.audio_duration > 0
                                                                ? ` · ${formatDuration(msg.metadata.audio_duration)}`
                                                                : ''}
                                                        </span>
                                                    </div>
                                                )}
                                                <audio
                                                    controls
                                                    preload="metadata"
                                                    className="h-9 max-w-full"
                                                >
                                                    <source
                                                        src={mediaSrc}
                                                        type={msg.media_mime || 'audio/ogg'}
                                                    />
                                                </audio>
                                            </div>
                                        )}

                                        {msg.message_type === 'document' && mediaSrc && (
                                            <a
                                                href={mediaSrc}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                download={msg.media_filename || undefined}
                                                className={cn(
                                                    'flex items-center gap-2 rounded-lg border px-3 py-2 text-xs font-medium transition-colors',
                                                    isOutbound
                                                        ? 'border-white/20 bg-white/10 text-white hover:bg-white/15'
                                                        : 'bg-muted hover:bg-muted/80',
                                                )}
                                            >
                                                <FileText className="size-4 shrink-0" />
                                                <span className="max-w-[220px] truncate">
                                                    {msg.media_filename || 'Descargar documento'}
                                                </span>
                                                <Download className="size-3.5 shrink-0" />
                                            </a>
                                        )}

                                        {locationMeta ? (
                                            <div
                                                className={cn(
                                                    'space-y-1.5 rounded-lg border p-2.5 text-xs',
                                                    isOutbound
                                                        ? 'border-white/20 bg-white/10 text-white'
                                                        : 'bg-muted/60 text-foreground',
                                                )}
                                            >
                                                <div className="flex items-start gap-2">
                                                    <MapPin className="mt-0.5 size-4 shrink-0" />
                                                    <div className="min-w-0 space-y-0.5">
                                                        <p className="font-semibold">
                                                            {locationMeta.name || 'Ubicación'}
                                                        </p>
                                                        {locationMeta.address && (
                                                            <p className="opacity-85">
                                                                {locationMeta.address}
                                                            </p>
                                                        )}
                                                    </div>
                                                </div>
                                                {locationMeta.maps_url && (
                                                    <a
                                                        href={locationMeta.maps_url}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className={cn(
                                                            'inline-flex items-center gap-1 rounded-md px-2 py-1 text-[11px] font-medium underline underline-offset-2',
                                                            isOutbound
                                                                ? 'bg-black/15 text-white hover:bg-black/25'
                                                                : 'bg-background text-primary hover:bg-muted',
                                                        )}
                                                    >
                                                        <ExternalLink className="size-3" />
                                                        Abrir en Google Maps
                                                    </a>
                                                )}
                                            </div>
                                        ) : msg.body?.trim() ? (
                                            <p className="break-words leading-relaxed">
                                                {renderWhatsAppFormattedText(msg.body)}
                                            </p>
                                        ) : !hasVisibleContent ? (
                                            <p
                                                className={cn(
                                                    'text-xs italic',
                                                    isOutbound
                                                        ? 'text-emerald-100/75'
                                                        : 'text-muted-foreground',
                                                )}
                                            >
                                                Mensaje sin contenido o multimedia no disponible
                                            </p>
                                        ) : null}

                                        {isOutbound && msg.status === 'failed' && (
                                            <div className="mt-1.5 flex flex-wrap items-center justify-between gap-2 rounded-md border border-rose-300/40 bg-rose-500/10 px-2 py-1.5 text-[10px] text-rose-100">
                                                <span className="min-w-0 flex-1 break-words">
                                                    {hasSuccessfulRetry
                                                        ? 'Se reenvió correctamente; el mensaje fallido original se conserva en el historial.'
                                                        : String(msg.metadata?.error || 'No se pudo entregar el mensaje.')}
                                                </span>
                                                {onRetryMessage && !hasSuccessfulRetry && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        className="h-6 shrink-0 gap-1 border-rose-200/40 px-2 text-[10px] text-rose-50 hover:bg-rose-500/20"
                                                        disabled={retryingMessageId === msg.id}
                                                        onClick={async (event) => {
                                                            event.stopPropagation();
                                                            setRetryingMessageId(msg.id);
                                                            try {
                                                                await onRetryMessage(msg.id);
                                                            } finally {
                                                                setRetryingMessageId(null);
                                                            }
                                                        }}
                                                    >
                                                        <RefreshCw className={cn('size-3', retryingMessageId === msg.id && 'animate-spin')} />
                                                        Reintentar
                                                    </Button>
                                                )}
                                            </div>
                                        )}

                                        <div
                                            className={cn(
                                                'flex items-center justify-end gap-1 pt-0.5 text-[10px] tabular-nums',
                                                isNote
                                                    ? 'text-amber-700/80 dark:text-amber-300/80'
                                                    : isOutbound
                                                      ? 'text-emerald-100/80'
                                                      : 'text-muted-foreground',
                                            )}
                                        >
                                            <span>{timeLabel}</span>
                                            {isOutbound && (
                                                <MessageStatusTicks status={msg.status} />
                                            )}
                                        </div>
                                        </div>

                                        {!isNote && !isOutbound && renderHoverTools()}
                                    </div>

                                    {reactionBadges.length > 0 && (
                                        <div className="flex flex-wrap items-center gap-1 px-1">
                                            {reactionBadges.map((item) => (
                                                <button
                                                    key={item.emoji}
                                                    type="button"
                                                    disabled={!onReactToMessage}
                                                    onClick={() =>
                                                        void onReactToMessage?.(
                                                            msg.id,
                                                            item.emoji,
                                                        )
                                                    }
                                                    title={item.names.join(', ')}
                                                    className={cn(
                                                        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] shadow-2xs transition-colors',
                                                        item.includesAgent
                                                            ? 'border-emerald-500/45 bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                                            : 'border-border bg-card text-foreground hover:bg-muted',
                                                    )}
                                                >
                                                    <span>{item.emoji}</span>
                                                    {item.count > 1 && (
                                                        <span className="text-[10px] font-semibold tabular-nums">
                                                            {item.count}
                                                        </span>
                                                    )}
                                                </button>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            </React.Fragment>
                        );
                    })
                )}
                <div ref={endOfMessagesRef} />
            </div>

            {/* Banda discreta de mensajes programados pendientes */}
            {scheduledMessages.length > 0 && (
                <div className="border-t border-indigo-500/20 bg-indigo-500/[0.06] px-4 py-2">
                    <button
                        type="button"
                        onClick={() => setScheduledExpanded((prev) => !prev)}
                        className="flex w-full items-center justify-between gap-2 text-xs font-medium text-indigo-700 dark:text-indigo-300"
                    >
                        <span className="flex items-center gap-1.5">
                            <CalendarClock className="size-3.5 shrink-0" />
                            <span>
                                {scheduledMessages.length === 1
                                    ? '1 mensaje programado en este chat'
                                    : `${scheduledMessages.length} mensajes programados en este chat`}
                            </span>
                        </span>
                        {scheduledExpanded ? (
                            <ChevronDown className="size-3.5" />
                        ) : (
                            <ChevronUp className="size-3.5" />
                        )}
                    </button>

                    {scheduledExpanded && (
                        <div className="mt-2 space-y-1.5">
                            {scheduledMessages.map((sm) => (
                                <div
                                    key={sm.id}
                                    className="flex items-start justify-between gap-2 rounded-lg border border-indigo-500/20 bg-card px-3 py-2 text-xs"
                                >
                                    <div className="min-w-0 flex-1 space-y-0.5">
                                        <div className="flex flex-wrap items-center gap-1.5 text-[11px] font-semibold text-indigo-700 dark:text-indigo-300">
                                            {sm.status === 'failed' ? (
                                                <AlertCircle className="size-3 shrink-0 text-rose-500" />
                                            ) : (
                                                <Clock className="size-3 shrink-0" />
                                            )}
                                            <span>{formatScheduledDateTime(sm.scheduled_for)}</span>
                                            {sm.status === 'failed' && <span className="text-rose-600">· Fallido</span>}
                                            {sm.status === 'processing' && <span>· Enviando</span>}
                                            {sm.sender?.name && (
                                                <span className="font-normal text-muted-foreground">
                                                    · {sm.sender.name}
                                                </span>
                                            )}
                                        </div>
                                        <p className="line-clamp-2 text-foreground/90">{sm.body}</p>
                                        {sm.error_message && (
                                            <p className="line-clamp-2 text-[10px] text-rose-600" title={sm.error_message}>
                                                {sm.error_message}
                                            </p>
                                        )}
                                    </div>
                                    {sm.status === 'failed' && onRetryScheduledMessage && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="size-7 shrink-0 text-muted-foreground hover:text-emerald-600"
                                            title="Reintentar envío"
                                            onClick={() => onRetryScheduledMessage(sm.id)}
                                        >
                                            <RefreshCw className="size-3.5" />
                                        </Button>
                                    )}
                                    {onCancelScheduledMessage && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="size-7 shrink-0 text-muted-foreground hover:text-destructive"
                                            title="Cancelar envío programado"
                                            onClick={() => onCancelScheduledMessage(sm.id)}
                                            disabled={sm.status !== 'pending'}
                                        >
                                            <Trash2 className="size-3.5" />
                                        </Button>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            )}

            {/* Compositor unificado tipo tarjeta */}
            <form onSubmit={handleSubmit} className="relative border-t bg-card/85 p-3.5">
                {quickReplyMatches.length > 0 && (
                    <div className="absolute right-3.5 bottom-full left-3.5 z-20 mb-2 max-h-56 overflow-y-auto rounded-xl border bg-popover p-1.5 shadow-lg">
                        <p className="px-2.5 py-1 text-[11px] font-semibold text-muted-foreground">
                            Respuestas rápidas y plantillas FixSale
                        </p>
                        {quickReplyMatches.map((qr) => (
                            <button
                                key={qr.key}
                                type="button"
                                onClick={() => {
                                    setBody(qr.body);
                                    textareaRef.current?.focus();
                                }}
                                className="flex w-full items-start justify-between gap-3 rounded-lg px-2.5 py-2 text-left text-xs transition-colors hover:bg-accent"
                            >
                                <div className="min-w-0 flex-1 space-y-0.5">
                                    <div className="flex items-center gap-1.5">
                                        <span className="font-semibold text-emerald-600 dark:text-emerald-400">
                                            {qr.shortcut}
                                        </span>
                                        <span className="truncate font-medium">{qr.title}</span>
                                        <Badge
                                            variant="outline"
                                            className="px-1.5 py-0 text-[9px]"
                                        >
                                            {qr.source}
                                        </Badge>
                                    </div>
                                    <p className="line-clamp-1 text-[11px] text-muted-foreground">
                                        {qr.body}
                                    </p>
                                </div>
                            </button>
                        ))}
                    </div>
                )}

                <input
                    ref={fileInputRef}
                    type="file"
                    className="hidden"
                    accept="image/*,application/pdf,audio/*,.doc,.docx,.xls,.xlsx"
                    onChange={(e) => attachSelectedFile(e.target.files?.[0] ?? null)}
                />

                <div
                    className={cn(
                        'overflow-hidden rounded-xl border bg-background transition-colors focus-within:ring-2',
                        isInternalNote
                            ? 'border-amber-500/45 bg-amber-500/[0.06] focus-within:ring-amber-500/30'
                            : 'border-border focus-within:ring-emerald-500/25',
                    )}
                >
                    {/* Cabecera del compositor: modo + adjunto */}
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border/60 px-2.5 py-1.5">
                        <div className="inline-flex rounded-lg bg-muted/80 p-0.5">
                            <button
                                type="button"
                                onClick={() => setIsInternalNote(false)}
                                className={cn(
                                    'rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                    !isInternalNote
                                        ? 'bg-background text-foreground shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                WhatsApp
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    setIsInternalNote(true);
                                    attachSelectedFile(null);
                                    setReplyingTo(null);
                                    setScheduleOpen(false);
                                }}
                                className={cn(
                                    'flex items-center gap-1.5 rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                    isInternalNote
                                        ? 'bg-amber-500 text-amber-950 shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                <StickyNote className="size-3.5" />
                                Nota interna
                            </button>
                        </div>

                        {selectedFile && (
                            <div className="flex items-center gap-2 rounded-md border bg-muted/70 px-2.5 py-1 text-xs">
                                {selectedFilePreviewUrl ? (
                                    <img
                                        src={selectedFilePreviewUrl}
                                        alt={selectedFile.name}
                                        className="size-6 rounded object-cover"
                                    />
                                ) : (
                                    <Paperclip className="size-3.5 text-muted-foreground" />
                                )}
                                <span className="max-w-[180px] truncate font-medium">
                                    {selectedFile.name}
                                </span>
                                <span className="text-[11px] text-muted-foreground">
                                    ({formatFileSize(selectedFile.size)})
                                </span>
                                <button
                                    type="button"
                                    onClick={() => {
                                        attachSelectedFile(null);

                                        if (fileInputRef.current) {
                                            fileInputRef.current.value = '';
                                        }
                                    }}
                                    className="ml-0.5 text-muted-foreground hover:text-foreground"
                                    aria-label="Quitar archivo"
                                >
                                    <X className="size-3.5" />
                                </button>
                            </div>
                        )}
                    </div>

                    {/* Vista previa del mensaje citado */}
                    {replyingTo && !isInternalNote && (
                        <div className="flex items-center justify-between gap-2 border-b border-border/60 bg-emerald-500/[0.06] px-3 py-1.5 text-xs">
                            <div className="min-w-0 flex-1 border-l-2 border-emerald-500 pl-2.5">
                                <p className="text-[11px] font-semibold text-emerald-700 dark:text-emerald-300">
                                    Respondiendo a{' '}
                                    {replyingTo.direction === 'outbound'
                                        ? replyingTo.sender?.name || 'tu mensaje'
                                        : contactDisplayName}
                                </p>
                                <p className="truncate text-[11px] text-muted-foreground">
                                    {formatReplySnippet(replyingTo)}
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setReplyingTo(null)}
                                className="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                aria-label="Cancelar cita"
                            >
                                <X className="size-3.5" />
                            </button>
                        </div>
                    )}

                    {/* Área de texto o barra activa de grabación de voz */}
                    {isRecording ? (
                        <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-4">
                            <div className="flex items-center gap-3">
                                <span className="relative flex size-3">
                                    <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-rose-500 opacity-75" />
                                    <span className="relative inline-flex size-3 rounded-full bg-rose-500" />
                                </span>
                                <div className="space-y-0.5">
                                    <p className="text-xs font-semibold text-foreground">
                                        Grabando nota de voz...
                                    </p>
                                    <p className="font-mono text-xs text-rose-600 tabular-nums dark:text-rose-400">
                                        {formatDuration(recordingSeconds)}
                                    </p>
                                </div>
                            </div>
                            <div className="flex items-center gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="h-8 gap-1.5 text-xs text-destructive hover:text-destructive"
                                    onClick={() => stopVoiceRecording(true)}
                                >
                                    <Trash2 className="size-3.5" />
                                    Cancelar
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    className="h-8 gap-1.5 bg-emerald-600 px-3.5 text-xs font-medium text-white hover:bg-emerald-700"
                                    disabled={sending}
                                    onClick={() => stopVoiceRecording(false)}
                                >
                                    {sending ? (
                                        <Loader2 className="size-3.5 animate-spin" />
                                    ) : (
                                        <Send className="size-3.5" />
                                    )}
                                    Enviar nota de voz
                                </Button>
                            </div>
                        </div>
                    ) : (
                        <>
                            {recordingError && (
                                <div className="flex items-center justify-between gap-2 bg-rose-500/10 px-3.5 py-1.5 text-xs text-rose-600 dark:text-rose-400">
                                    <span>{recordingError}</span>
                                    <button
                                        type="button"
                                        onClick={() => setRecordingError(null)}
                                        aria-label="Cerrar aviso"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                </div>
                            )}

                            {/* Área de texto holgada */}
                            <textarea
                                ref={textareaRef}
                                value={body}
                                onChange={(e) => {
                                    setBody(e.target.value);

                                    if (!isInternalNote && e.target.value.trim()) {
                                        onNotifyTyping?.();
                                    }
                                }}
                                onPaste={handlePaste}
                                onKeyDown={handleKeyDown}
                                rows={2}
                                placeholder={
                                    isInternalNote
                                        ? 'Escribe una nota interna solo visible para tu equipo...'
                                        : 'Escribe un mensaje, pega una imagen (Ctrl+V) o escribe / para plantillas...'
                                }
                                className="max-h-36 min-h-[60px] w-full resize-none bg-transparent px-3.5 py-2.5 text-sm leading-relaxed outline-none placeholder:text-muted-foreground"
                            />

                            {/* Barra inferior de acciones dentro de la tarjeta */}
                            <div className="flex items-center justify-between gap-2 border-t border-border/60 bg-muted/20 px-2.5 py-2">
                                <div className="flex items-center gap-1.5">
                                    {!isInternalNote && (
                                        <>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                className="h-8 gap-1.5 px-2.5 text-xs text-muted-foreground hover:text-foreground"
                                                onClick={() => fileInputRef.current?.click()}
                                            >
                                                <Paperclip className="size-3.5" />
                                                <span className="hidden sm:inline">Adjuntar</span>
                                            </Button>

                                            {canRecordAudio && (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    className="h-8 gap-1.5 px-2.5 text-xs text-muted-foreground hover:text-emerald-600 dark:hover:text-emerald-400"
                                                    onClick={startVoiceRecording}
                                                    disabled={sending}
                                                    title="Grabar nota de voz desde el micrófono"
                                                >
                                                    <Mic className="size-3.5" />
                                                    <span className="hidden sm:inline">Audio</span>
                                                </Button>
                                            )}

                                            {combinedTemplates.length > 0 && (
                                                <Popover>
                                                    <PopoverTrigger asChild>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            className="h-8 gap-1.5 px-2.5 text-xs text-muted-foreground hover:text-foreground"
                                                        >
                                                            <Zap className="size-3.5 text-amber-500" />
                                                            <span className="hidden sm:inline">
                                                                Plantillas
                                                            </span>
                                                        </Button>
                                                    </PopoverTrigger>
                                                    <PopoverContent
                                                        align="start"
                                                        className="max-h-72 w-80 overflow-y-auto p-1.5"
                                                    >
                                                        <p className="px-2.5 py-1.5 text-[11px] font-semibold text-muted-foreground">
                                                            Plantillas y respuestas rápidas
                                                        </p>
                                                        {combinedTemplates.map((tpl) => (
                                                            <button
                                                                key={tpl.key}
                                                                type="button"
                                                                onClick={() => {
                                                                    setBody(tpl.body);
                                                                    textareaRef.current?.focus();
                                                                }}
                                                                className="w-full space-y-0.5 rounded-lg px-2.5 py-2 text-left text-xs transition-colors hover:bg-accent"
                                                            >
                                                                <div className="flex items-center justify-between gap-2">
                                                                    <span className="truncate font-medium">
                                                                        {tpl.title}
                                                                    </span>
                                                                    <span className="shrink-0 text-[10px] text-muted-foreground">
                                                                        {tpl.source ===
                                                                        'Plantilla FixSale'
                                                                            ? 'FixSale'
                                                                            : tpl.shortcut}
                                                                    </span>
                                                                </div>
                                                                <p className="line-clamp-1 text-[11px] text-muted-foreground">
                                                                    {tpl.body}
                                                                </p>
                                                            </button>
                                                        ))}
                                                    </PopoverContent>
                                                </Popover>
                                            )}

                                            {onSendLocation && defaultLocationSucursal && (
                                                <div className="inline-flex items-center">
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        disabled={sending || sendingLocation}
                                                        onClick={() =>
                                                            handleQuickLocationSend(
                                                                defaultLocationSucursal.id,
                                                            )
                                                        }
                                                        className={cn(
                                                            'h-8 gap-1.5 px-2.5 text-xs text-muted-foreground hover:text-emerald-600 dark:hover:text-emerald-400',
                                                            sucursales.length > 1 && 'rounded-r-none pr-1.5',
                                                        )}
                                                        title={`Compartir ubicación de ${defaultLocationSucursal.nombre} en 1 clic`}
                                                    >
                                                        {sendingLocation ? (
                                                            <Loader2 className="size-3.5 animate-spin" />
                                                        ) : (
                                                            <MapPin className="size-3.5" />
                                                        )}
                                                        <span className="hidden sm:inline">
                                                            Ubicación
                                                        </span>
                                                    </Button>
                                                    {sucursales.length > 1 && (
                                                        <Popover>
                                                            <PopoverTrigger asChild>
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    disabled={sending || sendingLocation}
                                                                    className="h-8 w-5 rounded-l-none px-0 text-muted-foreground hover:text-foreground"
                                                                    title="Elegir otra sucursal para compartir"
                                                                >
                                                                    <ChevronDown className="size-3" />
                                                                </Button>
                                                            </PopoverTrigger>
                                                            <PopoverContent
                                                                align="start"
                                                                className="w-64 space-y-1 p-1.5"
                                                            >
                                                                <p className="px-2 py-1 text-[11px] font-semibold text-muted-foreground">
                                                                    Enviar mapa de sucursal
                                                                </p>
                                                                {sucursales.map((suc) => (
                                                                    <button
                                                                        key={suc.id}
                                                                        type="button"
                                                                        onClick={() =>
                                                                            handleQuickLocationSend(
                                                                                suc.id,
                                                                            )
                                                                        }
                                                                        className="flex w-full items-start gap-2 rounded-md px-2 py-1.5 text-left text-xs hover:bg-muted"
                                                                    >
                                                                        <MapPin className="mt-0.5 size-3.5 shrink-0 text-emerald-500" />
                                                                        <span className="min-w-0">
                                                                            <span className="block truncate font-medium">
                                                                                {suc.nombre}
                                                                            </span>
                                                                            {suc.direccion && (
                                                                                <span className="block truncate text-[10px] text-muted-foreground">
                                                                                    {suc.direccion}
                                                                                </span>
                                                                            )}
                                                                        </span>
                                                                    </button>
                                                                ))}
                                                            </PopoverContent>
                                                        </Popover>
                                                    )}
                                                </div>
                                            )}
                                        </>
                                    )}

                                    <span className="hidden pl-1.5 text-[11px] text-muted-foreground xl:inline">
                                        Enter enviar · Shift+Enter nueva línea
                                    </span>
                                </div>

                                <div className="flex items-center gap-1.5">
                                    {!isInternalNote && !selectedFile && onScheduleMessage && (
                                        <Popover
                                            open={scheduleOpen}
                                            onOpenChange={(open) => {
                                                setScheduleOpen(open);

                                                if (open && !scheduleDateTime) {
                                                    applySchedulePreset('tomorrow9');
                                                }
                                            }}
                                        >
                                            <PopoverTrigger asChild>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={sending || !body.trim()}
                                                    className="h-8 gap-1.5 px-2.5 text-xs text-muted-foreground hover:text-foreground"
                                                    title="Programar este mensaje para enviarlo más tarde"
                                                >
                                                    <CalendarClock className="size-3.5" />
                                                    <span className="hidden sm:inline">Programar</span>
                                                </Button>
                                            </PopoverTrigger>
                                            <PopoverContent
                                                align="end"
                                                className="w-72 space-y-3 p-3.5"
                                            >
                                                <div className="space-y-0.5">
                                                    <p className="text-xs font-semibold">
                                                        Programar envío
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        Se enviará automáticamente por WhatsApp en la fecha elegida.
                                                    </p>
                                                </div>

                                                <div className="grid grid-cols-3 gap-1.5">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        className="h-7 px-2 text-[11px]"
                                                        onClick={() => applySchedulePreset('1h')}
                                                    >
                                                        En 1 hora
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        className="h-7 px-2 text-[11px]"
                                                        onClick={() =>
                                                            applySchedulePreset('tomorrow9')
                                                        }
                                                    >
                                                        Mañana 9h
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        className="h-7 px-2 text-[11px]"
                                                        onClick={() =>
                                                            applySchedulePreset('monday9')
                                                        }
                                                    >
                                                        Lunes 9h
                                                    </Button>
                                                </div>

                                                <div className="space-y-1">
                                                    <label className="text-[11px] font-medium text-muted-foreground">
                                                        Fecha y hora exacta
                                                    </label>
                                                    <input
                                                        type="datetime-local"
                                                        value={scheduleDateTime}
                                                        onChange={(e) =>
                                                            setScheduleDateTime(e.target.value)
                                                        }
                                                        className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs shadow-xs outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                                    />
                                                </div>

                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    disabled={
                                                        scheduling ||
                                                        !body.trim() ||
                                                        !scheduleDateTime
                                                    }
                                                    onClick={handleScheduleSubmit}
                                                    className="h-8 w-full gap-1.5 bg-indigo-600 text-xs font-medium text-white hover:bg-indigo-700"
                                                >
                                                    {scheduling ? (
                                                        <Loader2 className="size-3.5 animate-spin" />
                                                    ) : (
                                                        <CalendarClock className="size-3.5" />
                                                    )}
                                                    Confirmar programación
                                                </Button>
                                            </PopoverContent>
                                        </Popover>
                                    )}

                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={sending || (!body.trim() && !selectedFile)}
                                        className={cn(
                                            'h-8 gap-1.5 px-4 text-xs font-medium',
                                            isInternalNote
                                                ? 'bg-amber-500 text-amber-950 hover:bg-amber-600'
                                                : 'bg-emerald-600 text-white hover:bg-emerald-700',
                                        )}
                                    >
                                        {sending ? (
                                            <Loader2 className="size-3.5 animate-spin" />
                                        ) : (
                                            <Send className="size-3.5" />
                                        )}
                                        {isInternalNote ? 'Guardar nota' : 'Enviar'}
                                    </Button>
                                </div>
                            </div>
                        </>
                    )}
                </div>
            </form>

            <Dialog
                open={Boolean(previewImageUrl)}
                onOpenChange={() => setPreviewImageUrl(null)}
            >
                <DialogContent className="max-w-3xl p-2">
                    {previewImageUrl && (
                        <img
                            src={previewImageUrl}
                            alt="Vista previa"
                            className="max-h-[80vh] w-full rounded object-contain"
                        />
                    )}
                </DialogContent>
            </Dialog>

            {/* Modal de reenvío de mensaje */}
            <Dialog
                open={Boolean(forwardingMessage)}
                onOpenChange={(open) => {
                    if (!open) {
                        setForwardingMessage(null);
                        setForwardSearch('');
                        setForwardPhone('');
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Reenviar mensaje</DialogTitle>
                        <DialogDescription>
                            Elige una conversación abierta o escribe un número de WhatsApp destino.
                        </DialogDescription>
                    </DialogHeader>

                    {forwardingMessage && (
                        <div className="space-y-4">
                            <div className="rounded-lg border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                                {forwardingMessage.body?.trim()
                                    ? stripWhatsAppMarkdown(forwardingMessage.body).slice(0, 140)
                                    : forwardingMessage.media_filename || 'Mensaje multimedia'}
                            </div>

                            <div className="space-y-2">
                                <Label className="text-xs font-medium">
                                    Conversaciones recientes
                                </Label>
                                <div className="relative">
                                    <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                                    <Input
                                        value={forwardSearch}
                                        onChange={(e) => setForwardSearch(e.target.value)}
                                        placeholder="Buscar por nombre o teléfono..."
                                        className="h-8 pl-8 text-xs"
                                    />
                                </div>
                                <div className="custom-scrollbar max-h-44 space-y-1 overflow-y-auto rounded-lg border p-1.5">
                                    {forwardCandidates.length === 0 ? (
                                        <p className="py-4 text-center text-xs text-muted-foreground">
                                            No hay conversaciones disponibles con ese filtro.
                                        </p>
                                    ) : (
                                        forwardCandidates.slice(0, 15).map((cand) => (
                                            <button
                                                key={cand.id}
                                                type="button"
                                                disabled={forwardingBusy}
                                                onClick={() =>
                                                    handleForwardSubmit({
                                                        targetConversationId: cand.id,
                                                    })
                                                }
                                                className="flex w-full items-center justify-between gap-2 rounded-md px-2.5 py-2 text-left text-xs transition-colors hover:bg-muted"
                                            >
                                                <div className="min-w-0">
                                                    <p className="truncate font-medium">
                                                        {cand.contact?.name ||
                                                            formatPhoneDisplay(cand.contact?.phone)}
                                                    </p>
                                                    <p className="truncate text-[11px] text-muted-foreground">
                                                        {formatPhoneDisplay(cand.contact?.phone)}
                                                    </p>
                                                </div>
                                                <Forward className="size-3.5 shrink-0 text-emerald-600" />
                                            </button>
                                        ))
                                    )}
                                </div>
                            </div>

                            <div className="space-y-1.5 border-t pt-3">
                                <Label className="text-xs font-medium">
                                    O enviar a un número nuevo
                                </Label>
                                <div className="flex items-center gap-2">
                                    <Input
                                        value={forwardPhone}
                                        onChange={(e) => setForwardPhone(e.target.value)}
                                        placeholder="Ej. 584121234567"
                                        className="h-9 text-xs"
                                    />
                                    <Button
                                        type="button"
                                        size="sm"
                                        disabled={forwardingBusy || !forwardPhone.trim()}
                                        className="h-9 shrink-0 gap-1.5 bg-emerald-600 px-3 text-xs text-white hover:bg-emerald-700"
                                        onClick={() =>
                                            handleForwardSubmit({
                                                phone: forwardPhone.trim(),
                                                sucursalId: conversation.sucursal_id ?? null,
                                            })
                                        }
                                    >
                                        {forwardingBusy ? (
                                            <Loader2 className="size-3.5 animate-spin" />
                                        ) : (
                                            <Forward className="size-3.5" />
                                        )}
                                        Enviar
                                    </Button>
                                </div>
                            </div>
                        </div>
                    )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setForwardingMessage(null)}
                        >
                            Cerrar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
