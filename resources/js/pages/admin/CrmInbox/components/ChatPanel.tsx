import {
    Bot,
    Check,
    CheckCheck,
    Clock,
    Download,
    FileText,
    Paperclip,
    PauseCircle,
    Send,
    StickyNote,
    Tag as TagIcon,
    X,
    AlertCircle,
    Zap,
} from 'lucide-react';
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
} from '@/components/ui/dialog';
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
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import type {
    ConversationStatus,
    CrmAgent,
    CrmConversation,
    CrmMessage,
    CrmQuickReply,
    CrmTag,
    FixSaleWhatsAppTemplate,
} from '../types';

interface ChatPanelProps {
    conversation: CrmConversation | null;
    messages: CrmMessage[];
    agents: CrmAgent[];
    tags: CrmTag[];
    quickReplies: CrmQuickReply[];
    whatsappTemplates?: FixSaleWhatsAppTemplate[];
    externalDraft?: string | null;
    onExternalDraftConsumed?: () => void;
    loadingMessages: boolean;
    sending: boolean;
    onSendMessage: (payload: { body: string; isInternalNote: boolean; file: File | null }) => Promise<boolean>;
    onUpdateConversation: (payload: {
        status?: ConversationStatus;
        assigned_user_id?: number | null;
        tag_ids?: number[];
        bot_paused?: boolean;
    }) => Promise<void>;
}

function MessageStatusTicks({ status }: { status: CrmMessage['status'] }) {
    if (status === 'queued') {
        return <Clock className="size-3.5 text-primary-foreground/70" />;
    }
    if (status === 'failed') {
        return <AlertCircle className="size-3.5 text-destructive" />;
    }
    if (status === 'delivered') {
        return <CheckCheck className="size-3.5 text-primary-foreground/80" />;
    }
    if (status === 'read') {
        return <CheckCheck className="size-3.5 text-sky-300" />;
    }
    return <Check className="size-3.5 text-primary-foreground/80" />;
}

export default function ChatPanel({
    conversation,
    messages,
    agents,
    tags,
    quickReplies,
    whatsappTemplates = [],
    externalDraft,
    onExternalDraftConsumed,
    loadingMessages,
    sending,
    onSendMessage,
    onUpdateConversation,
}: ChatPanelProps) {
    const [body, setBody] = useState('');
    const [isInternalNote, setIsInternalNote] = useState(false);
    const [selectedFile, setSelectedFile] = useState<File | null>(null);
    const [previewImageUrl, setPreviewImageUrl] = useState<string | null>(null);

    const fileInputRef = useRef<HTMLInputElement | null>(null);
    const endOfMessagesRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        endOfMessagesRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [messages.length, conversation?.id]);

    useEffect(() => {
        if (externalDraft) {
            setIsInternalNote(false);
            setBody(externalDraft);
            onExternalDraftConsumed?.();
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

    const handleSubmit = async (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        if (!conversation || sending) return;
        if (!body.trim() && !selectedFile) return;

        const ok = await onSendMessage({
            body: body.trim(),
            isInternalNote,
            file: selectedFile,
        });

        if (ok) {
            setBody('');
            setSelectedFile(null);
            if (fileInputRef.current) {
                fileInputRef.current.value = '';
            }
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
            <div className="flex h-full flex-col items-center justify-center bg-muted/20 p-8 text-center">
                <p className="text-sm font-medium text-muted-foreground">
                    Selecciona una conversación o inicia un chat nuevo para comenzar.
                </p>
            </div>
        );
    }

    const activeTagIds = conversation.tags?.map((t) => t.id) ?? [];
    const isBotPaused = Boolean(
        conversation.bot_paused ||
            (conversation.bot_paused_until &&
                new Date(conversation.bot_paused_until).getTime() > Date.now()),
    );

    const toggleTag = (tagId: number) => {
        const nextIds = activeTagIds.includes(tagId)
            ? activeTagIds.filter((id) => id !== tagId)
            : [...activeTagIds, tagId];
        onUpdateConversation({ tag_ids: nextIds });
    };

    return (
        <div className="flex h-full flex-col bg-background min-w-0">
            {/* Cabecera del chat */}
            <div className="flex flex-wrap items-center justify-between gap-2 border-b bg-card px-4 py-2.5">
                <div className="min-w-0">
                    <div className="flex items-center gap-2">
                        <h3 className="text-sm font-semibold truncate">
                            {conversation.contact?.name || conversation.contact?.phone}
                        </h3>
                        <Badge variant="outline" className="text-[11px]">
                            {conversation.contact?.phone}
                        </Badge>
                        {conversation.sucursal?.nombre && (
                            <Badge variant="secondary" className="text-[11px]">
                                {conversation.sucursal.nombre}
                            </Badge>
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        variant={isBotPaused ? 'outline' : 'secondary'}
                        size="sm"
                        onClick={() => onUpdateConversation({ bot_paused: !isBotPaused })}
                        className={cn(
                            'h-8 gap-1.5 text-xs',
                            isBotPaused
                                ? 'border-amber-500/50 text-amber-600 dark:text-amber-400'
                                : 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 hover:bg-emerald-500/25',
                        )}
                        title={
                            isBotPaused
                                ? 'Bot pausado para este chat. Haz clic para reactivarlo.'
                                : 'Bot activo en este chat. Haz clic para pausarlo.'
                        }
                    >
                        {isBotPaused ? (
                            <>
                                <PauseCircle className="size-3.5" />
                                Bot pausado
                            </>
                        ) : (
                            <>
                                <Bot className="size-3.5" />
                                Bot activo
                            </>
                        )}
                    </Button>

                    <Select
                        value={conversation.assigned_user_id ? String(conversation.assigned_user_id) : 'unassigned'}
                        onValueChange={(v) =>
                            onUpdateConversation({ assigned_user_id: v === 'unassigned' ? null : Number(v) })
                        }
                    >
                        <SelectTrigger className="h-8 w-40 text-xs">
                            <SelectValue placeholder="Asignar agente" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="unassigned">Sin asignar</SelectItem>
                            {agents.map((ag) => (
                                <SelectItem key={ag.id} value={String(ag.id)}>
                                    {ag.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Select
                        value={conversation.status}
                        onValueChange={(v) => onUpdateConversation({ status: v as ConversationStatus })}
                    >
                        <SelectTrigger className="h-8 w-32 text-xs">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="open">Abierto</SelectItem>
                            <SelectItem value="pending">Pendiente</SelectItem>
                            <SelectItem value="resolved">Resuelto</SelectItem>
                        </SelectContent>
                    </Select>

                    <Popover>
                        <PopoverTrigger asChild>
                            <Button variant="outline" size="sm" className="h-8 gap-1 text-xs">
                                <TagIcon className="size-3.5" />
                                Etiquetas ({activeTagIds.length})
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent align="end" className="w-56 p-2 space-y-1">
                            <p className="text-xs font-semibold px-1.5 pb-1">Etiquetas de conversación</p>
                            {tags.length === 0 ? (
                                <p className="text-xs text-muted-foreground px-1.5 py-2">
                                    Crea etiquetas desde la barra derecha.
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
                                                'flex w-full items-center justify-between rounded px-2 py-1.5 text-xs hover:bg-muted',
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
                                            {checked && <Check className="size-3.5 text-primary" />}
                                        </button>
                                    );
                                })
                            )}
                        </PopoverContent>
                    </Popover>
                </div>
            </div>

            {/* Historial de mensajes */}
            <div className="flex-1 overflow-y-auto p-4 space-y-3 bg-muted/20">
                {loadingMessages ? (
                    <div className="text-center text-xs text-muted-foreground py-8">
                        Cargando mensajes...
                    </div>
                ) : messages.length === 0 ? (
                    <div className="text-center text-xs text-muted-foreground py-8">
                        Aún no hay mensajes en esta conversación.
                    </div>
                ) : (
                    messages.map((msg) => {
                        const isNote = msg.direction === 'internal_note';
                        const isOutbound = msg.direction === 'outbound';
                        const mediaSrc =
                            msg.media_url ||
                            ((msg.metadata?.media_url_external as string | undefined) ?? null);
                        const timeLabel = new Date(msg.created_at).toLocaleTimeString([], {
                            hour: '2-digit',
                            minute: '2-digit',
                        });

                        return (
                            <div
                                key={msg.id}
                                className={cn(
                                    'flex flex-col max-w-[78%]',
                                    isNote
                                        ? 'mx-auto w-full max-w-md items-center'
                                        : isOutbound
                                          ? 'ml-auto items-end'
                                          : 'mr-auto items-start',
                                )}
                            >
                                <div
                                    className={cn(
                                        'rounded-2xl px-3.5 py-2 text-sm shadow-sm space-y-1.5',
                                        isNote
                                            ? 'w-full rounded-lg border border-amber-300 bg-amber-50 text-amber-950 dark:bg-amber-950/40 dark:border-amber-700 dark:text-amber-100'
                                            : isOutbound
                                              ? 'bg-primary text-primary-foreground rounded-br-sm'
                                              : 'bg-card border text-foreground rounded-bl-sm',
                                    )}
                                >
                                    {isNote && (
                                        <div className="flex items-center gap-1.5 text-[11px] font-semibold text-amber-700 dark:text-amber-300">
                                            <StickyNote className="size-3.5" />
                                            Nota interna {msg.sender?.name ? `· ${msg.sender.name}` : ''}
                                        </div>
                                    )}

                                    {!isNote && isOutbound && Boolean(msg.metadata?.is_bot) && (
                                        <div className="flex items-center gap-1 text-[10px] font-semibold opacity-90">
                                            <Bot className="size-3" />
                                            <span>Bot Automático</span>
                                        </div>
                                    )}

                                    {!isNote && isOutbound && Boolean(msg.metadata?.is_system_notification) && (
                                        <div className="flex items-center gap-1 text-[10px] font-semibold opacity-90">
                                            <span>
                                                🔧 Notificación FixSale
                                                {msg.metadata?.numero_orden ? ` · #${String(msg.metadata.numero_orden)}` : ''}
                                            </span>
                                        </div>
                                    )}

                                    {!isNote && isOutbound && !msg.metadata?.is_bot && !msg.metadata?.is_system_notification && msg.sender?.name && (
                                        <div className="text-[10px] font-semibold opacity-80">
                                            {msg.sender.name}
                                        </div>
                                    )}

                                    {msg.message_type === 'image' && mediaSrc && (
                                        <button
                                            type="button"
                                            onClick={() => setPreviewImageUrl(mediaSrc)}
                                            className="block overflow-hidden rounded-lg border border-black/10"
                                        >
                                            <img
                                                src={mediaSrc}
                                                alt={msg.media_filename || 'Imagen'}
                                                className="max-h-60 w-auto object-cover"
                                            />
                                        </button>
                                    )}

                                    {msg.message_type === 'audio' && mediaSrc && (
                                        <audio controls preload="metadata" className="max-w-full h-9">
                                            <source src={mediaSrc} type={msg.media_mime || 'audio/ogg'} />
                                        </audio>
                                    )}

                                    {msg.message_type === 'document' && mediaSrc && (
                                        <a
                                            href={mediaSrc}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            download={msg.media_filename || undefined}
                                            className={cn(
                                                'flex items-center gap-2 rounded-lg border px-2.5 py-2 text-xs font-medium',
                                                isOutbound
                                                    ? 'border-primary-foreground/20 bg-primary-foreground/10 text-primary-foreground'
                                                    : 'bg-muted hover:bg-muted/80',
                                            )}
                                        >
                                            <FileText className="size-4 shrink-0" />
                                            <span className="truncate max-w-[200px]">
                                                {msg.media_filename || 'Descargar documento'}
                                            </span>
                                            <Download className="size-3.5 shrink-0" />
                                        </a>
                                    )}

                                    {msg.body && (
                                        <p className="whitespace-pre-wrap break-words leading-relaxed">
                                            {msg.body}
                                        </p>
                                    )}

                                    <div
                                        className={cn(
                                            'flex items-center justify-end gap-1 text-[10px]',
                                            isNote
                                                ? 'text-amber-700/80 dark:text-amber-300/80'
                                                : isOutbound
                                                  ? 'text-primary-foreground/80'
                                                  : 'text-muted-foreground',
                                        )}
                                    >
                                        <span>{timeLabel}</span>
                                        {isOutbound && <MessageStatusTicks status={msg.status} />}
                                    </div>
                                </div>
                            </div>
                        );
                    })
                )}
                <div ref={endOfMessagesRef} />
            </div>

            {/* Composer */}
            <form onSubmit={handleSubmit} className="relative border-t bg-card p-3 space-y-2">
                {quickReplyMatches.length > 0 && (
                    <div className="absolute bottom-full left-3 right-3 mb-1 max-h-52 overflow-y-auto rounded-lg border bg-popover p-1 shadow-lg z-20">
                        <p className="px-2 py-1 text-[11px] font-semibold text-muted-foreground">
                            Respuestas rápidas y plantillas FixSale
                        </p>
                        {quickReplyMatches.map((qr) => (
                            <button
                                key={qr.key}
                                type="button"
                                onClick={() => setBody(qr.body)}
                                className="flex w-full items-start justify-between gap-3 rounded-md px-2 py-1.5 text-left text-xs hover:bg-accent"
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="flex items-center gap-1.5">
                                        <span className="font-semibold text-primary">{qr.shortcut}</span>
                                        <span className="font-medium truncate">{qr.title}</span>
                                        <Badge variant="outline" className="text-[9px] px-1 py-0">
                                            {qr.source}
                                        </Badge>
                                    </div>
                                    <p className="text-[11px] text-muted-foreground line-clamp-1">{qr.body}</p>
                                </div>
                            </button>
                        ))}
                    </div>
                )}

                <div className="flex items-center justify-between gap-2">
                    <div className="inline-flex rounded-lg bg-muted p-0.5">
                        <button
                            type="button"
                            onClick={() => setIsInternalNote(false)}
                            className={cn(
                                'rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                !isInternalNote
                                    ? 'bg-background text-foreground shadow-sm'
                                    : 'text-muted-foreground',
                            )}
                        >
                            Responder WhatsApp
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                setIsInternalNote(true);
                                setSelectedFile(null);
                            }}
                            className={cn(
                                'rounded-md px-2.5 py-1 text-xs font-medium transition-colors flex items-center gap-1',
                                isInternalNote
                                    ? 'bg-amber-400 text-amber-950 shadow-sm'
                                    : 'text-muted-foreground',
                            )}
                        >
                            <StickyNote className="size-3.5" />
                            Nota Interna
                        </button>
                    </div>

                    {selectedFile && (
                        <div className="flex items-center gap-1.5 rounded-md bg-muted px-2 py-1 text-xs">
                            <Paperclip className="size-3" />
                            <span className="max-w-[180px] truncate">{selectedFile.name}</span>
                            <button
                                type="button"
                                onClick={() => {
                                    setSelectedFile(null);
                                    if (fileInputRef.current) fileInputRef.current.value = '';
                                }}
                                className="text-muted-foreground hover:text-foreground"
                            >
                                <X className="size-3.5" />
                            </button>
                        </div>
                    )}
                </div>

                <div className="flex items-end gap-2">
                    <input
                        ref={fileInputRef}
                        type="file"
                        className="hidden"
                        accept="image/*,application/pdf,audio/*,.doc,.docx,.xls,.xlsx"
                        onChange={(e) => setSelectedFile(e.target.files?.[0] ?? null)}
                    />
                    {!isInternalNote && (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                className="shrink-0"
                                onClick={() => fileInputRef.current?.click()}
                                title="Adjuntar imagen, PDF o audio"
                            >
                                <Paperclip className="size-4" />
                            </Button>
                            {combinedTemplates.length > 0 && (
                                <Popover>
                                    <PopoverTrigger asChild>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="icon"
                                            className="shrink-0"
                                            title="Insertar respuesta rápida o plantilla de FixSale"
                                        >
                                            <Zap className="size-4 text-amber-500" />
                                        </Button>
                                    </PopoverTrigger>
                                    <PopoverContent align="start" className="w-72 p-1.5 max-h-64 overflow-y-auto">
                                        <p className="px-2 py-1 text-[11px] font-semibold text-muted-foreground">
                                            Plantillas y respuestas rápidas
                                        </p>
                                        {combinedTemplates.map((tpl) => (
                                            <button
                                                key={tpl.key}
                                                type="button"
                                                onClick={() => setBody(tpl.body)}
                                                className="w-full rounded px-2 py-1.5 text-left text-xs hover:bg-accent space-y-0.5"
                                            >
                                                <div className="flex items-center justify-between gap-1">
                                                    <span className="font-medium truncate">{tpl.title}</span>
                                                    <span className="text-[10px] text-muted-foreground shrink-0">
                                                        {tpl.source === 'Plantilla FixSale' ? 'FixSale' : tpl.shortcut}
                                                    </span>
                                                </div>
                                                <p className="text-[11px] text-muted-foreground line-clamp-1">
                                                    {tpl.body}
                                                </p>
                                            </button>
                                        ))}
                                    </PopoverContent>
                                </Popover>
                            )}
                        </>
                    )}
                    <Textarea
                        value={body}
                        onChange={(e) => setBody(e.target.value)}
                        onKeyDown={handleKeyDown}
                        rows={2}
                        placeholder={
                            isInternalNote
                                ? 'Escribe una nota interna solo visible para tu equipo...'
                                : 'Escribe un mensaje o / para respuestas rápidas (Enter para enviar)...'
                        }
                        className={cn(
                            'min-h-[44px] max-h-32 resize-none text-sm',
                            isInternalNote && 'border-amber-300 bg-amber-50/50 dark:bg-amber-950/20',
                        )}
                    />
                    <Button
                        type="submit"
                        disabled={sending || (!body.trim() && !selectedFile)}
                        className={cn(
                            'shrink-0 gap-1.5',
                            isInternalNote && 'bg-amber-500 text-amber-950 hover:bg-amber-600',
                        )}
                    >
                        <Send className="size-4" />
                        {isInternalNote ? 'Guardar nota' : 'Enviar'}
                    </Button>
                </div>
            </form>

            <Dialog open={Boolean(previewImageUrl)} onOpenChange={() => setPreviewImageUrl(null)}>
                <DialogContent className="max-w-3xl p-2">
                    {previewImageUrl && (
                        <img
                            src={previewImageUrl}
                            alt="Vista previa"
                            className="max-h-[80vh] w-full object-contain rounded"
                        />
                    )}
                </DialogContent>
            </Dialog>
        </div>
    );
}
