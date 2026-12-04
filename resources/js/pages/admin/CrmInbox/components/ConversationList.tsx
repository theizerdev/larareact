import { MessageSquarePlus, Search } from 'lucide-react';
import React from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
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
    ConversationTab,
    CrmConversation,
    CrmSucursal,
    CrmTag,
} from '../types';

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
    loading: boolean;
    onOpenNewChat: () => void;
}

function formatShortTime(iso: string | null): string {
    if (!iso) return '';
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '';
    const now = new Date();
    const isToday =
        date.getDate() === now.getDate() &&
        date.getMonth() === now.getMonth() &&
        date.getFullYear() === now.getFullYear();

    if (isToday) {
        return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }
    return date.toLocaleDateString([], { day: '2-digit', month: '2-digit' });
}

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
    loading,
    onOpenNewChat,
}: ConversationListProps) {
    const tabs: { key: ConversationTab; label: string; count: number }[] = [
        { key: 'all', label: 'Todos', count: counts.all },
        { key: 'mine', label: 'Míos', count: counts.mine },
        { key: 'unassigned', label: 'Sin asignar', count: counts.unassigned },
        { key: 'resolved', label: 'Resueltos', count: counts.resolved },
    ];

    return (
        <div className="flex h-full flex-col border-r bg-card">
            <div className="border-b p-3 space-y-2.5">
                <div className="flex items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <h2 className="text-sm font-semibold">Conversaciones</h2>
                        {counts.unread_total > 0 && (
                            <Badge className="bg-emerald-500 text-white hover:bg-emerald-600 text-[11px] px-1.5 py-0">
                                {counts.unread_total} sin leer
                            </Badge>
                        )}
                    </div>
                    <Button size="sm" variant="default" className="h-8 gap-1.5 text-xs" onClick={onOpenNewChat}>
                        <MessageSquarePlus className="size-3.5" />
                        Nuevo chat
                    </Button>
                </div>

                <div className="relative">
                    <Search className="absolute left-2.5 top-1/2 size-3.5 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        value={search}
                        onChange={(e) => onSearchChange(e.target.value)}
                        placeholder="Buscar nombre, teléfono o mensaje..."
                        className="h-8 pl-8 text-xs"
                    />
                </div>

                <div className="grid grid-cols-2 gap-1 rounded-lg bg-muted p-1">
                    {tabs.map((t) => (
                        <button
                            key={t.key}
                            type="button"
                            onClick={() => onTabChange(t.key)}
                            className={cn(
                                'flex items-center justify-between gap-1 rounded-md px-2 py-1 text-[11px] font-medium transition-colors',
                                tab === t.key
                                    ? 'bg-background text-foreground shadow-sm'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            <span>{t.label}</span>
                            <span className="rounded-full bg-muted-foreground/15 px-1.5 py-0 text-[10px]">
                                {t.count}
                            </span>
                        </button>
                    ))}
                </div>

                <div className="grid grid-cols-2 gap-1.5">
                    <Select value={tagId || 'all'} onValueChange={(v) => onTagIdChange(v === 'all' ? '' : v)}>
                        <SelectTrigger className="h-7 text-[11px]">
                            <SelectValue placeholder="Etiqueta" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">Todas etiquetas</SelectItem>
                            {tags.map((tag) => (
                                <SelectItem key={tag.id} value={String(tag.id)}>
                                    {tag.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Select value={sucursalId || 'all'} onValueChange={(v) => onSucursalIdChange(v === 'all' ? '' : v)}>
                        <SelectTrigger className="h-7 text-[11px]">
                            <SelectValue placeholder="Sucursal" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">Todas sucursales</SelectItem>
                            {sucursales.map((suc) => (
                                <SelectItem key={suc.id} value={String(suc.id)}>
                                    {suc.nombre}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
            </div>

            <div className="flex-1 overflow-y-auto divide-y">
                {loading && conversations.length === 0 ? (
                    <div className="p-6 text-center text-xs text-muted-foreground">
                        Cargando conversaciones...
                    </div>
                ) : conversations.length === 0 ? (
                    <div className="p-6 text-center text-xs text-muted-foreground">
                        No hay conversaciones en esta vista.
                    </div>
                ) : (
                    conversations.map((conv) => {
                        const isSelected = conv.id === selectedId;
                        const contactTitle = conv.contact?.name || conv.contact?.phone || 'Sin nombre';
                        return (
                            <button
                                key={conv.id}
                                type="button"
                                onClick={() => onSelect(conv)}
                                className={cn(
                                    'w-full text-left px-3 py-2.5 transition-colors hover:bg-muted/50 flex flex-col gap-1',
                                    isSelected && 'bg-primary/10 hover:bg-primary/10 border-l-2 border-l-primary',
                                )}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-sm font-medium truncate">{contactTitle}</span>
                                    <span className="text-[11px] text-muted-foreground shrink-0">
                                        {formatShortTime(conv.last_message_at)}
                                    </span>
                                </div>

                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-xs text-muted-foreground truncate">
                                        {conv.last_message_preview || conv.contact?.phone}
                                    </span>
                                    {conv.unread_count > 0 && (
                                        <span className="inline-flex min-w-5 h-5 items-center justify-center rounded-full bg-emerald-500 px-1.5 text-[11px] font-semibold text-white shrink-0">
                                            {conv.unread_count}
                                        </span>
                                    )}
                                </div>

                                <div className="flex flex-wrap items-center gap-1 pt-0.5">
                                    {conv.bot_paused && (
                                        <span className="rounded bg-amber-500/20 px-1.5 py-0.5 text-[10px] font-medium text-amber-700 dark:text-amber-300">
                                            Asesor
                                        </span>
                                    )}
                                    {conv.assigned_user && (
                                        <span className="rounded bg-muted px-1.5 py-0.5 text-[10px] text-muted-foreground">
                                            {conv.assigned_user.name}
                                        </span>
                                    )}
                                    {conv.tags?.slice(0, 3).map((tag) => (
                                        <span
                                            key={tag.id}
                                            className="rounded px-1.5 py-0.5 text-[10px] font-medium text-white"
                                            style={{ backgroundColor: tag.color || '#3b82f6' }}
                                        >
                                            {tag.name}
                                        </span>
                                    ))}
                                </div>
                            </button>
                        );
                    })
                )}
            </div>
        </div>
    );
}
