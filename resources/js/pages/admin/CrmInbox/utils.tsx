import React from 'react';
import type { CrmConversation, CrmSlaConfig } from './types';

const AVATAR_PALETTE = [
    'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 ring-emerald-500/25',
    'bg-sky-500/15 text-sky-700 dark:text-sky-300 ring-sky-500/25',
    'bg-violet-500/15 text-violet-700 dark:text-violet-300 ring-violet-500/25',
    'bg-amber-500/15 text-amber-700 dark:text-amber-300 ring-amber-500/25',
    'bg-rose-500/15 text-rose-700 dark:text-rose-300 ring-rose-500/25',
    'bg-cyan-500/15 text-cyan-700 dark:text-cyan-300 ring-cyan-500/25',
    'bg-indigo-500/15 text-indigo-700 dark:text-indigo-300 ring-indigo-500/25',
    'bg-teal-500/15 text-teal-700 dark:text-teal-300 ring-teal-500/25',
];

export function getInitials(name?: string | null, phone?: string | null): string {
    const cleanName = (name ?? '')
        .replace(/[^\p{L}\p{N}\s]/gu, ' ')
        .trim();

    if (cleanName) {
        const parts = cleanName.split(/\s+/).filter(Boolean);

        if (parts.length >= 2) {
            return `${parts[0][0]}${parts[1][0]}`.toUpperCase();
        }

        return parts[0].slice(0, 2).toUpperCase();
    }

    const digits = (phone ?? '').replace(/\D/g, '');

    if (digits.length >= 2) {
        return digits.slice(-2);
    }

    return '?';
}

export function getAvatarClasses(seed: string): string {
    let hash = 0;

    for (let i = 0; i < seed.length; i += 1) {
        hash = (hash * 31 + seed.charCodeAt(i)) >>> 0;
    }

    return AVATAR_PALETTE[hash % AVATAR_PALETTE.length];
}

export function formatPhoneDisplay(phone?: string | null): string {
    const digits = (phone ?? '').replace(/\D/g, '');

    if (!digits) {
        return phone ?? '';
    }

    if (digits.length === 12) {
        return `+${digits.slice(0, 2)} ${digits.slice(2, 5)} ${digits.slice(5, 8)} ${digits.slice(8)}`;
    }

    if (digits.length === 11) {
        return `+${digits.slice(0, 1)} ${digits.slice(1, 4)} ${digits.slice(4, 7)} ${digits.slice(7)}`;
    }

    if (digits.length === 13) {
        return `+${digits.slice(0, 3)} ${digits.slice(3, 6)} ${digits.slice(6, 9)} ${digits.slice(9)}`;
    }

    return `+${digits}`;
}

export function formatShortTime(iso: string | null): string {
    if (!iso) {
        return '';
    }

    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const now = new Date();
    const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
    const startOfDate = new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime();
    const diffDays = Math.round((startOfToday - startOfDate) / 86400000);

    if (diffDays === 0) {
        return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    if (diffDays === 1) {
        return 'Ayer';
    }

    return date.toLocaleDateString('es', { day: 'numeric', month: 'short' });
}

export function formatDateSeparator(iso: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const now = new Date();
    const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
    const startOfDate = new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime();
    const diffDays = Math.round((startOfToday - startOfDate) / 86400000);

    if (diffDays === 0) {
        return 'Hoy';
    }

    if (diffDays === 1) {
        return 'Ayer';
    }

    const includeYear = date.getFullYear() !== now.getFullYear();

    return date.toLocaleDateString('es', {
        day: 'numeric',
        month: 'short',
        ...(includeYear ? { year: 'numeric' } : {}),
    });
}

export function getDateKey(iso: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`;
}

export function stripWhatsAppMarkdown(text: string): string {
    return text
        .replace(/\*([^*\n]+)\*/g, '$1')
        .replace(/_([^_\n]+)_/g, '$1')
        .replace(/~([^~\n]+)~/g, '$1')
        .replace(/`([^`\n]+)`/g, '$1')
        .replace(/\s+/g, ' ')
        .trim();
}

export function getFirstName(fullName?: string | null): string {
    const trimmed = (fullName ?? '').trim();

    if (!trimmed) {
        return '';
    }

    return trimmed.split(/\s+/)[0];
}

const TOKEN_REGEX = /(https?:\/\/[^\s]+|\*[^*\n]+\*|_[^_\n]+_|~[^~\n]+~|`[^`\n]+`)/g;

export function renderWhatsAppFormattedText(text: string): React.ReactNode {
    const lines = text.split('\n');

    return lines.map((line, lineIdx) => {
        const nodes: React.ReactNode[] = [];
        let lastIndex = 0;

        TOKEN_REGEX.lastIndex = 0;
        let match: RegExpExecArray | null = TOKEN_REGEX.exec(line);

        while (match !== null) {
            if (match.index > lastIndex) {
                nodes.push(line.slice(lastIndex, match.index));
            }

            const token = match[0];
            const key = `${lineIdx}-${match.index}`;

            if (token.startsWith('http://') || token.startsWith('https://')) {
                nodes.push(
                    <a
                        key={key}
                        href={token}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="underline underline-offset-2 break-all hover:opacity-80"
                    >
                        {token}
                    </a>,
                );
            } else if (token.startsWith('*') && token.endsWith('*') && token.length > 2) {
                nodes.push(
                    <strong key={key} className="font-semibold">
                        {token.slice(1, -1)}
                    </strong>,
                );
            } else if (token.startsWith('_') && token.endsWith('_') && token.length > 2) {
                nodes.push(
                    <em key={key} className="italic">
                        {token.slice(1, -1)}
                    </em>,
                );
            } else if (token.startsWith('~') && token.endsWith('~') && token.length > 2) {
                nodes.push(
                    <del key={key} className="line-through opacity-75">
                        {token.slice(1, -1)}
                    </del>,
                );
            } else if (token.startsWith('`') && token.endsWith('`') && token.length > 2) {
                nodes.push(
                    <code key={key} className="rounded bg-black/15 px-1 py-0.5 font-mono text-[0.85em] dark:bg-white/15">
                        {token.slice(1, -1)}
                    </code>,
                );
            } else {
                nodes.push(token);
            }

            lastIndex = match.index + token.length;
            match = TOKEN_REGEX.exec(line);
        }

        if (lastIndex < line.length) {
            nodes.push(line.slice(lastIndex));
        }

        return (
            <React.Fragment key={lineIdx}>
                {nodes}
                {lineIdx < lines.length - 1 && <br />}
            </React.Fragment>
        );
    });
}

export function playNotificationSound(): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        const AudioCtx =
            window.AudioContext ||
            (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;

        if (!AudioCtx) {
            return;
        }

        const ctx = new AudioCtx();
        const now = ctx.currentTime;

        const playTone = (freq: number, startOffset: number, duration: number) => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();

            osc.type = 'sine';
            osc.frequency.setValueAtTime(freq, now + startOffset);

            gain.gain.setValueAtTime(0.0001, now + startOffset);
            gain.gain.exponentialRampToValueAtTime(0.075, now + startOffset + 0.015);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + startOffset + duration);

            osc.connect(gain);
            gain.connect(ctx.destination);

            osc.start(now + startOffset);
            osc.stop(now + startOffset + duration + 0.02);
        };

        playTone(880, 0, 0.14);
        playTone(1174.66, 0.09, 0.18);

        window.setTimeout(() => {
            ctx.close().catch(() => {});
        }, 450);
    } catch {
        // El navegador puede bloquear AudioContext antes de una interacción del usuario
    }
}

export function showDesktopNotification(
    title: string,
    body: string,
    onClick?: () => void,
): void {
    if (typeof window === 'undefined' || !('Notification' in window)) {
        return;
    }

    if (Notification.permission !== 'granted') {
        return;
    }

    try {
        const notification = new Notification(title, {
            body: body.slice(0, 140),
            tag: 'fixsale-crm-inbox',
        });

        notification.onclick = () => {
            window.focus();
            onClick?.();
            notification.close();
        };
    } catch {
        // Ignorar si el navegador restringe notificaciones en este contexto
    }
}

export interface SlaState {
    level: 'ok' | 'warning' | 'critical';
    minutes: number;
}

export function getSlaState(
    conv: CrmConversation,
    slaConfig: CrmSlaConfig,
    nowMs: number,
): SlaState {
    if (conv.status === 'resolved' || !conv.last_customer_message_at) {
        return { level: 'ok', minutes: 0 };
    }

    const custMs = new Date(conv.last_customer_message_at).getTime();

    if (Number.isNaN(custMs)) {
        return { level: 'ok', minutes: 0 };
    }

    if (conv.last_agent_reply_at) {
        const agentMs = new Date(conv.last_agent_reply_at).getTime();

        if (!Number.isNaN(agentMs) && agentMs >= custMs) {
            return { level: 'ok', minutes: 0 };
        }
    }

    const minutes = Math.max(0, Math.floor((nowMs - custMs) / 60000));
    const warningMin = Math.max(1, slaConfig.warning_minutes || 10);
    const criticalMin = Math.max(warningMin + 1, slaConfig.critical_minutes || 30);

    if (minutes >= criticalMin) {
        return { level: 'critical', minutes };
    }

    if (minutes >= warningMin) {
        return { level: 'warning', minutes };
    }

    return { level: 'ok', minutes };
}

export function formatMinutesShort(minutes: number): string {
    const safe = Math.max(0, Math.floor(minutes));

    if (safe < 60) {
        return `${safe}m`;
    }

    if (safe < 1440) {
        const hours = Math.floor(safe / 60);
        const remMins = safe % 60;

        return remMins > 0 ? `${hours}h ${remMins}m` : `${hours}h`;
    }

    const days = Math.floor(safe / 1440);
    const remHours = Math.floor((safe % 1440) / 60);

    return remHours > 0 ? `${days}d ${remHours}h` : `${days}d`;
}

export function formatScheduledDateTime(iso: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const now = new Date();
    const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
    const startOfDate = new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime();
    const diffDays = Math.round((startOfDate - startOfToday) / 86400000);
    const timePart = date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    if (diffDays === 0) {
        return `Hoy ${timePart}`;
    }

    if (diffDays === 1) {
        return `Mañana ${timePart}`;
    }

    const datePart = date.toLocaleDateString('es', { day: 'numeric', month: 'short' });

    return `${datePart}, ${timePart}`;
}
