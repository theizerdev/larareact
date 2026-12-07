import {
    ArrowDown,
    ArrowUp,
    Bot,
    CalendarClock,
    Clock,
    Copy,
    FlaskConical,
    ListTree,
    Loader2,
    MessageSquareText,
    Pencil,
    Play,
    Plus,
    RotateCcw,
    Save,
    Search,
    Send,
    Shield,
    Sparkles,
    Star,
    Trash2,
    Users,
    X,
} from 'lucide-react';
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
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
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import type {
    BotActionType,
    BotMatchType,
    CrmAgent,
    CrmBotMenuOption,
    CrmBotRuleRecord,
    CrmBotSettingRecord,
    CrmBotSimulationResult,
    CrmCsatSummary,
    CrmSlaConfig,
    CrmSucursal,
    CrmTag,
} from '../types';

interface BotConfigModalProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    sucursales: CrmSucursal[];
    tags: CrmTag[];
    agents: CrmAgent[];
    csrfToken: string;
    onBotStatusChanged: (enabled: boolean) => void;
    onSlaConfigChanged?: (sla: CrmSlaConfig) => void;
}

type SectionKey = 'general' | 'menu' | 'hours' | 'handoff' | 'followups' | 'team' | 'rules' | 'simulator';

const ACTION_META: Record<BotActionType, { label: string; hint: string }> = {
    reply: { label: 'Responder texto fijo', hint: 'Envía exactamente el texto que escribas abajo.' },
    repair_status: { label: 'Consultar reparación FixSale', hint: 'Busca las órdenes del cliente por teléfono o número de orden.' },
    catalog_search: { label: 'Buscar en catálogo', hint: 'Busca servicios y productos con precio y disponibilidad.' },
    branch_info: { label: 'Info y horario de sucursal', hint: 'Responde con dirección, horario y teléfono de la sucursal.' },
    lead_capture: { label: 'Pre-orden en borrador guiada', hint: 'Pide marca/modelo y falla; crea un borrador solo después de la confirmación del cliente.' },
    sale_draft: { label: 'Pre-venta en borrador', hint: 'Permite elegir varios productos o servicios y guarda una pre-venta sin cobro ni movimiento de inventario.' },
    handoff_human: { label: 'Escalar a asesor humano', hint: 'Avisa al cliente, etiqueta “Atención Humana” y pausa el bot.' },
};

const MATCH_META: Record<BotMatchType, { label: string; hint: string }> = {
    contains: { label: 'Contiene', hint: 'El mensaje incluye la palabra en cualquier parte.' },
    exact: { label: 'Exacta', hint: 'El mensaje completo es igual a la palabra.' },
    starts_with: { label: 'Empieza por', hint: 'El mensaje comienza con la palabra.' },
    regex: { label: 'Regex', hint: 'Expresión regular avanzada, ej. /garant(i|í)a/i' },
};

const WEEK_DAYS = [
    { day: 1, label: 'Lun' },
    { day: 2, label: 'Mar' },
    { day: 3, label: 'Mié' },
    { day: 4, label: 'Jue' },
    { day: 5, label: 'Vie' },
    { day: 6, label: 'Sáb' },
    { day: 7, label: 'Dom' },
];

const TEMPLATE_VARIABLES = ['{{nombre}}', '{{empresa}}', '{{sucursal}}', '{{horario}}', '{{direccion}}'];

const MAX_MENU_OPTIONS = 10;

interface SimMessage {
    id: number;
    from: 'user' | 'bot' | 'note';
    text: string;
    meta?: string;
}

interface RuleForm {
    name: string;
    keywords: string[];
    match_type: BotMatchType;
    action_type: BotActionType;
    response_text: string;
    assign_tag_id: string;
    assign_user_id: string;
    priority: string;
    is_active: boolean;
}

const EMPTY_RULE_FORM: RuleForm = {
    name: '',
    keywords: [],
    match_type: 'contains',
    action_type: 'reply',
    response_text: '',
    assign_tag_id: 'none',
    assign_user_id: 'none',
    priority: '10',
    is_active: true,
};

function ruleToForm(rule: CrmBotRuleRecord): RuleForm {
    return {
        name: rule.name,
        keywords: [...rule.keywords],
        match_type: rule.match_type,
        action_type: rule.action_type,
        response_text: rule.response_text ?? '',
        assign_tag_id: rule.assign_tag_id ? String(rule.assign_tag_id) : 'none',
        assign_user_id: rule.assign_user_id ? String(rule.assign_user_id) : 'none',
        priority: String(rule.priority ?? 10),
        is_active: rule.is_active,
    };
}

function SectionCard({
    title,
    description,
    action,
    children,
}: {
    title: string;
    description?: string;
    action?: React.ReactNode;
    children: React.ReactNode;
}) {
    return (
        <section className="rounded-xl border bg-card">
            <div className="flex flex-wrap items-start justify-between gap-3 border-b px-5 py-3.5">
                <div className="space-y-0.5">
                    <h3 className="text-sm font-semibold">{title}</h3>
                    {description && <p className="text-xs text-muted-foreground">{description}</p>}
                </div>
                {action}
            </div>
            <div className="space-y-4 p-5">{children}</div>
        </section>
    );
}

function KeywordInput({
    value,
    onChange,
}: {
    value: string[];
    onChange: (next: string[]) => void;
}) {
    const [draft, setDraft] = useState('');

    const commit = (raw: string) => {
        const parts = raw
            .split(',')
            .map((p) => p.trim())
            .filter(Boolean);

        if (parts.length === 0) {
return;
}

        const merged = [...value];
        parts.forEach((p) => {
            if (!merged.some((k) => k.toLowerCase() === p.toLowerCase())) {
merged.push(p);
}
        });
        onChange(merged);
        setDraft('');
    };

    return (
        <div className="flex min-h-10 flex-wrap items-center gap-1.5 rounded-md border bg-background px-2 py-1.5 focus-within:ring-2 focus-within:ring-ring/40">
            {value.map((kw) => (
                <span
                    key={kw}
                    className="inline-flex items-center gap-1 rounded-md bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary"
                >
                    {kw}
                    <button
                        type="button"
                        onClick={() => onChange(value.filter((k) => k !== kw))}
                        className="rounded-sm opacity-70 hover:opacity-100"
                        aria-label={`Quitar ${kw}`}
                    >
                        <X className="size-3" />
                    </button>
                </span>
            ))}
            <input
                value={draft}
                onChange={(e) => {
                    const v = e.target.value;

                    if (v.includes(',')) {
                        commit(v);
                    } else {
                        setDraft(v);
                    }
                }}
                onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        commit(draft);
                    } else if (e.key === 'Backspace' && draft === '' && value.length > 0) {
                        onChange(value.slice(0, -1));
                    }
                }}
                onBlur={() => commit(draft)}
                placeholder={value.length === 0 ? 'Escribe una palabra y presiona Enter…' : 'Agregar otra…'}
                className="min-w-[140px] flex-1 bg-transparent py-0.5 text-sm outline-none placeholder:text-muted-foreground"
            />
        </div>
    );
}

export default function BotConfigModal({
    open,
    onOpenChange,
    sucursales,
    tags,
    agents,
    csrfToken,
    onBotStatusChanged,
    onSlaConfigChanged,
}: BotConfigModalProps) {
    const [section, setSection] = useState<SectionKey>('general');
    const [setting, setSetting] = useState<CrmBotSettingRecord | null>(null);
    const [savedSnapshot, setSavedSnapshot] = useState<string>('');
    const [rules, setRules] = useState<CrmBotRuleRecord[]>([]);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);

    // Reglas
    const [ruleSearch, setRuleSearch] = useState('');
    const [ruleFilter, setRuleFilter] = useState<'all' | 'active' | 'inactive'>('all');
    const [editingRuleId, setEditingRuleId] = useState<number | null>(null);
    const [ruleForm, setRuleForm] = useState<RuleForm>(EMPTY_RULE_FORM);
    const [savingRule, setSavingRule] = useState(false);
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);

    // Simulador
    const [simPhone, setSimPhone] = useState('');
    const [simInput, setSimInput] = useState('');
    const [simState, setSimState] = useState<string | null>(null);
    const [simMessages, setSimMessages] = useState<SimMessage[]>([]);
    const [simLoading, setSimLoading] = useState(false);
    const [csatSummary, setCsatSummary] = useState<CrmCsatSummary | null>(null);
    const [runningFollowups, setRunningFollowups] = useState(false);
    const simEndRef = useRef<HTMLDivElement | null>(null);
    const welcomeRef = useRef<HTMLTextAreaElement | null>(null);

    const isDirty = setting !== null && JSON.stringify(setting) !== savedSnapshot;

    const jsonHeaders = useMemo(
        () => ({
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken,
        }),
        [csrfToken],
    );

    useEffect(() => {
        if (!open) {
            return;
        }

        let cancelled = false;

        const run = async () => {
            try {
                const [res, csatRes] = await Promise.all([
                    fetch('/admin/crm-inbox/api/bot/config', {
                        headers: { Accept: 'application/json' },
                    }),
                    fetch('/admin/crm-inbox/api/bot/csat-summary', {
                        headers: { Accept: 'application/json' },
                    }),
                ]);

                if (cancelled) {
                    return;
                }

                if (res.ok) {
                    const json = await res.json();

                    if (cancelled) {
                        return;
                    }

                    setSetting(json.setting);
                    setSavedSnapshot(JSON.stringify(json.setting));
                    setRules(json.rules ?? []);
                } else {
                    toast.error('No se pudo cargar la configuración del Bot');
                }

                if (csatRes.ok && !cancelled) {
                    const csatJson = await csatRes.json();

                    if (!cancelled) {
                        setCsatSummary(csatJson);
                    }
                }
            } finally {
                if (!cancelled) {
                    setLoading(false);
                }
            }
        };

        void run();

        return () => {
            cancelled = true;
        };
    }, [open]);

    useEffect(() => {
        simEndRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [simMessages.length]);

    const handleOpenChange = (next: boolean) => {
        if (!next && isDirty && !window.confirm('Tienes cambios sin guardar en la configuración del Bot. ¿Cerrar de todos modos?')) {
            return;
        }

        if (!next) {
            setConfirmDeleteId(null);
        }

        onOpenChange(next);
    };

    const patchSetting = (patch: Partial<CrmBotSettingRecord>) => {
        setSetting((prev) => (prev ? { ...prev, ...patch } : prev));
    };

    const handleSaveConfig = async () => {
        if (!setting) {
return;
}

        setSaving(true);

        try {
            const res = await fetch('/admin/crm-inbox/api/bot/config', {
                method: 'PUT',
                headers: jsonHeaders,
                body: JSON.stringify(setting),
            });
            const json = await res.json();

            if (res.ok) {
                setSetting(json.setting);
                setSavedSnapshot(JSON.stringify(json.setting));
                onBotStatusChanged(Boolean(json.setting?.is_enabled));

                if (json.setting) {
                    onSlaConfigChanged?.({
                        warning_minutes: Math.max(1, Number(json.setting.sla_warning_minutes || 10)),
                        critical_minutes: Math.max(2, Number(json.setting.sla_critical_minutes || 30)),
                    });
                }

                toast.success('Configuración guardada');
            } else {
                const firstError = json.errors ? (Object.values(json.errors)[0] as string[])?.[0] : null;
                toast.error(firstError || json.message || 'No se pudo guardar la configuración');
            }
        } finally {
            setSaving(false);
        }
    };

    const handleDiscard = () => {
        if (!savedSnapshot) {
return;
}

        setSetting(JSON.parse(savedSnapshot));
    };

    // ── Menú ───────────────────────────────────────────────
    const menuOptions = useMemo(() => setting?.menu_options ?? [], [setting?.menu_options]);

    const updateMenuOption = (idx: number, patch: Partial<CrmBotMenuOption>) => {
        const copy = [...menuOptions];
        copy[idx] = { ...copy[idx], ...patch };
        patchSetting({ menu_options: copy });
    };

    const moveMenuOption = (idx: number, dir: -1 | 1) => {
        const target = idx + dir;

        if (target < 0 || target >= menuOptions.length) {
return;
}

        const copy = [...menuOptions];
        [copy[idx], copy[target]] = [copy[target], copy[idx]];
        patchSetting({ menu_options: copy });
    };

    const addMenuOption = () => {
        if (menuOptions.length >= MAX_MENU_OPTIONS) {
return;
}

        const usedKeys = new Set(menuOptions.map((o) => o.key));
        let nextKey = menuOptions.length + 1;

        while (usedKeys.has(String(nextKey))) {
nextKey++;
}

        patchSetting({
            menu_options: [...menuOptions, { key: String(nextKey), label: '', action_type: 'reply', response_text: '' }],
        });
    };

    const removeMenuOption = (idx: number) => {
        patchSetting({ menu_options: menuOptions.filter((_, i) => i !== idx) });
    };

    const insertVariable = (variable: string) => {
        if (!setting) {
return;
}

        const el = welcomeRef.current;
        const current = setting.welcome_message ?? '';

        if (!el) {
            patchSetting({ welcome_message: current + variable });

            return;
        }

        const start = el.selectionStart ?? current.length;
        const end = el.selectionEnd ?? current.length;
        const next = current.slice(0, start) + variable + current.slice(end);
        patchSetting({ welcome_message: next });
        requestAnimationFrame(() => {
            el.focus();
            el.setSelectionRange(start + variable.length, start + variable.length);
        });
    };

    const toggleWorkingDay = (day: number) => {
        if (!setting) {
            return;
        }

        const exists = setting.working_days.includes(day);
        const next = exists
            ? setting.working_days.filter((d) => d !== day)
            : [...setting.working_days, day].sort((a, b) => a - b);
        patchSetting({ working_days: next });
    };

    const toggleAutoAssignAgent = (agentId: number) => {
        if (!setting) {
            return;
        }

        const current = setting.auto_assign_agent_ids ?? [];
        const exists = current.includes(agentId);
        const next = exists ? current.filter((id) => id !== agentId) : [...current, agentId];
        patchSetting({ auto_assign_agent_ids: next });
    };

    // ── Reglas ─────────────────────────────────────────────
    const filteredRules = useMemo(() => {
        const term = ruleSearch.trim().toLowerCase();

        return rules.filter((r) => {
            if (ruleFilter === 'active' && !r.is_active) {
return false;
}

            if (ruleFilter === 'inactive' && r.is_active) {
return false;
}

            if (!term) {
return true;
}

            return (
                r.name.toLowerCase().includes(term) ||
                r.keywords.some((k) => k.toLowerCase().includes(term)) ||
                (r.response_text ?? '').toLowerCase().includes(term)
            );
        });
    }, [rules, ruleSearch, ruleFilter]);

    const activeRulesCount = rules.filter((r) => r.is_active).length;

    const startNewRule = () => {
        setEditingRuleId(null);
        setRuleForm(EMPTY_RULE_FORM);
    };

    const startEditRule = (rule: CrmBotRuleRecord) => {
        setEditingRuleId(rule.id);
        setRuleForm(ruleToForm(rule));
    };

    const duplicateRule = (rule: CrmBotRuleRecord) => {
        setEditingRuleId(null);
        setRuleForm({ ...ruleToForm(rule), name: `${rule.name} (copia)` });
    };

    const needsResponseText = ruleForm.action_type === 'reply' || ruleForm.action_type === 'handoff_human';

    const handleSubmitRule = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!ruleForm.name.trim()) {
            toast.error('Ponle un nombre a la regla');

            return;
        }

        if (ruleForm.keywords.length === 0) {
            toast.error('Agrega al menos una palabra clave');

            return;
        }

        if (ruleForm.action_type === 'reply' && !ruleForm.response_text.trim()) {
            toast.error('Escribe el texto que responderá el bot');

            return;
        }

        const payload = {
            name: ruleForm.name.trim(),
            keywords: ruleForm.keywords,
            match_type: ruleForm.match_type,
            action_type: ruleForm.action_type,
            response_text: needsResponseText ? ruleForm.response_text.trim() || null : null,
            assign_tag_id: ruleForm.assign_tag_id === 'none' ? null : Number(ruleForm.assign_tag_id),
            assign_user_id: ruleForm.assign_user_id === 'none' ? null : Number(ruleForm.assign_user_id),
            priority: Math.min(999, Math.max(1, Number(ruleForm.priority) || 10)),
            is_active: ruleForm.is_active,
        };

        setSavingRule(true);

        try {
            const isEdit = editingRuleId !== null;
            const res = await fetch(
                isEdit ? `/admin/crm-inbox/api/bot/rules/${editingRuleId}` : '/admin/crm-inbox/api/bot/rules',
                {
                    method: isEdit ? 'PUT' : 'POST',
                    headers: jsonHeaders,
                    body: JSON.stringify(payload),
                },
            );
            const json = await res.json();

            if (res.ok && json.rule) {
                setRules((prev) => {
                    const next = isEdit ? prev.map((r) => (r.id === json.rule.id ? json.rule : r)) : [...prev, json.rule];

                    return [...next].sort((a, b) => a.priority - b.priority || a.id - b.id);
                });
                toast.success(isEdit ? 'Regla actualizada' : 'Regla creada');
                setEditingRuleId(json.rule.id);
                setRuleForm(ruleToForm(json.rule));
            } else {
                const firstError = json.errors ? (Object.values(json.errors)[0] as string[])?.[0] : null;
                toast.error(firstError || json.message || 'No se pudo guardar la regla');
            }
        } finally {
            setSavingRule(false);
        }
    };

    const handleToggleRule = async (rule: CrmBotRuleRecord) => {
        const res = await fetch(`/admin/crm-inbox/api/bot/rules/${rule.id}`, {
            method: 'PUT',
            headers: jsonHeaders,
            body: JSON.stringify({ is_active: !rule.is_active }),
        });
        const json = await res.json();

        if (res.ok && json.rule) {
            setRules((prev) => prev.map((r) => (r.id === rule.id ? json.rule : r)));

            if (editingRuleId === rule.id) {
                setRuleForm((f) => ({ ...f, is_active: json.rule.is_active }));
            }
        } else {
            toast.error('No se pudo cambiar el estado de la regla');
        }
    };

    const handleDeleteRule = async (id: number) => {
        const res = await fetch(`/admin/crm-inbox/api/bot/rules/${id}`, {
            method: 'DELETE',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
        });

        if (res.ok) {
            setRules((prev) => prev.filter((r) => r.id !== id));

            if (editingRuleId === id) {
startNewRule();
}

            setConfirmDeleteId(null);
            toast.success('Regla eliminada');
        } else {
            toast.error('No se pudo eliminar la regla');
        }
    };

    // ── Simulador ──────────────────────────────────────────
    const runSimulation = async (textToTest?: string, stateOverride?: string | null) => {
        const msg = (textToTest ?? simInput).trim();
        const stateToSend = stateOverride !== undefined ? stateOverride : simState;

        if (!msg || simLoading) {
return;
}

        setSimLoading(true);
        setSimMessages((prev) => [...prev, { id: Date.now(), from: 'user', text: msg }]);

        if (!textToTest) {
setSimInput('');
}

        try {
            const res = await fetch('/admin/crm-inbox/api/bot/simulate', {
                method: 'POST',
                headers: jsonHeaders,
                body: JSON.stringify({
                    message: msg,
                    phone: simPhone.trim() || null,
                    bot_state: stateToSend,
                }),
            });
            const json: CrmBotSimulationResult = await res.json();
            setSimState(json.next_state ?? null);

            if (json.matched && json.reply) {
                setSimMessages((prev) => [
                    ...prev,
                    {
                        id: Date.now() + 1,
                        from: 'bot',
                        text: json.reply as string,
                        meta: `${json.source} · ${json.action}${json.pause_bot ? ' · pausa bot' : ''}`,
                    },
                    ...(json.internal_note
                        ? [{ id: Date.now() + 2, from: 'note' as const, text: json.internal_note }]
                        : []),
                ]);
            } else {
                setSimMessages((prev) => [
                    ...prev,
                    { id: Date.now() + 1, from: 'note', text: 'El bot no generó respuesta para este mensaje.' },
                ]);
            }
        } catch {
            setSimMessages((prev) => [
                ...prev,
                { id: Date.now() + 1, from: 'note', text: 'Error al conectar con el simulador.' },
            ]);
        } finally {
            setSimLoading(false);
        }
    };

    const testRuleInSimulator = (keyword: string) => {
        setSection('simulator');
        setSimState(null);
        runSimulation(keyword, null);
    };

    const simPresets = useMemo(() => {
        const base = ['hola', ...menuOptions.map((o) => o.key).filter(Boolean)];
        const ruleKws = rules
            .filter((r) => r.is_active && r.match_type !== 'regex')
            .slice(0, 4)
            .map((r) => r.keywords[0])
            .filter(Boolean);

        return Array.from(new Set([...base, ...ruleKws, 'APROBAR']));
    }, [menuOptions, rules]);

    const handleRunFollowupsNow = async () => {
        if (runningFollowups) {
            return;
        }

        setRunningFollowups(true);

        try {
            const res = await fetch('/admin/crm-inbox/api/bot/followups/run', {
                method: 'POST',
                headers: jsonHeaders,
            });
            const json = await res.json();

            if (res.ok && json.stats) {
                const s = json.stats;
                toast.success(
                    `Seguimientos ejecutados: ${s.budget_reminders} presupuestos, ${s.pickup_reminders} retiros, ${s.csat_surveys} encuestas CSAT.`,
                );

                const csatRes = await fetch('/admin/crm-inbox/api/bot/csat-summary', {
                    headers: { Accept: 'application/json' },
                });

                if (csatRes.ok) {
                    setCsatSummary(await csatRes.json());
                }
            } else {
                toast.error(json.message || 'No se pudieron ejecutar los seguimientos');
            }
        } finally {
            setRunningFollowups(false);
        }
    };

    // ── Navegación ─────────────────────────────────────────
    const navItems: { key: SectionKey; label: string; icon: React.ElementType; badge?: string }[] = [
        { key: 'general', label: 'General y bienvenida', icon: Bot },
        { key: 'menu', label: 'Menú de opciones', icon: ListTree, badge: String(menuOptions.length) },
        { key: 'hours', label: 'Horario de atención', icon: Clock },
        { key: 'handoff', label: 'Asesor y anti-spam', icon: Shield },
        {
            key: 'followups',
            label: 'Seguimientos y CSAT',
            icon: CalendarClock,
            badge: csatSummary && csatSummary.total_responses > 0 ? `${csatSummary.average_rating}★` : undefined,
        },
        {
            key: 'team',
            label: 'Equipo y SLA',
            icon: Users,
            badge: setting?.auto_assign_enabled ? 'Auto' : undefined,
        },
        { key: 'rules', label: 'Reglas automáticas', icon: Sparkles, badge: String(rules.length) },
        { key: 'simulator', label: 'Simulador en vivo', icon: FlaskConical },
    ];

    const isSettingsSection =
        section === 'general' ||
        section === 'menu' ||
        section === 'hours' ||
        section === 'handoff' ||
        section === 'followups' ||
        section === 'team';

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent
                className="top-0 left-0 flex h-[100dvh] max-h-[100dvh] w-screen max-w-none translate-x-0 translate-y-0 flex-col gap-0 overflow-hidden rounded-none border-0 p-0 sm:max-w-none [&>button:last-child]:top-3.5 [&>button:last-child]:right-4"
            >
                {/* Cabecera */}
                <header className="flex flex-wrap items-center justify-between gap-3 border-b bg-card px-4 py-3 pr-14 sm:px-6 sm:pr-16">
                    <div className="flex min-w-0 items-center gap-3">
                        <div className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                            <Bot className="size-5" />
                        </div>
                        <div className="min-w-0">
                            <DialogTitle className="truncate text-base">Bot y automatizaciones</DialogTitle>
                            <DialogDescription className="truncate text-xs">
                                Bienvenida, menú, horarios, reglas por palabra clave y simulador conectado a FixSale.
                            </DialogDescription>
                        </div>
                    </div>

                    {setting && (
                        <div className="flex flex-wrap items-center gap-2">
                            <label className="flex items-center gap-2 rounded-lg border px-3 py-1.5 text-xs font-medium">
                                <span
                                    className={cn(
                                        'size-2 rounded-full',
                                        setting.is_enabled ? 'bg-emerald-500' : 'bg-muted-foreground/40',
                                    )}
                                />
                                {setting.is_enabled ? 'Bot activo' : 'Bot apagado'}
                                <Switch checked={setting.is_enabled} onCheckedChange={(v) => patchSetting({ is_enabled: v })} />
                            </label>
                            {isDirty && (
                                <>
                                    <Badge variant="outline" className="border-amber-500/50 text-amber-600 dark:text-amber-400">
                                        Cambios sin guardar
                                    </Badge>
                                    <Button type="button" variant="ghost" size="sm" className="h-8 gap-1.5 text-xs" onClick={handleDiscard}>
                                        <RotateCcw className="size-3.5" />
                                        Descartar
                                    </Button>
                                </>
                            )}
                            <Button
                                type="button"
                                size="sm"
                                className="h-8 gap-1.5 text-xs"
                                disabled={!isDirty || saving}
                                onClick={handleSaveConfig}
                            >
                                {saving ? <Loader2 className="size-3.5 animate-spin" /> : <Save className="size-3.5" />}
                                {saving ? 'Guardando…' : 'Guardar configuración'}
                            </Button>
                        </div>
                    )}
                </header>

                {loading || !setting ? (
                    <div className="flex flex-1 items-center justify-center gap-2 text-sm text-muted-foreground">
                        <Loader2 className="size-4 animate-spin" />
                        Cargando configuración del Bot…
                    </div>
                ) : (
                    <div className="flex min-h-0 flex-1 flex-col md:flex-row">
                        {/* Navegación lateral */}
                        <nav className="flex shrink-0 gap-1 overflow-x-auto border-b bg-muted/30 p-2 md:w-60 md:flex-col md:overflow-visible md:border-r md:border-b-0 md:p-3">
                            {navItems.map((item) => {
                                const Icon = item.icon;
                                const active = section === item.key;

                                return (
                                    <button
                                        key={item.key}
                                        type="button"
                                        onClick={() => setSection(item.key)}
                                        className={cn(
                                            'flex shrink-0 items-center gap-2.5 rounded-lg px-3 py-2 text-left text-sm transition-colors',
                                            active
                                                ? 'bg-background font-semibold text-foreground shadow-sm ring-1 ring-border'
                                                : 'text-muted-foreground hover:bg-background/60 hover:text-foreground',
                                        )}
                                    >
                                        <Icon className={cn('size-4 shrink-0', active && 'text-primary')} />
                                        <span className="whitespace-nowrap md:flex-1">{item.label}</span>
                                        {item.badge !== undefined && (
                                            <span className="rounded-full bg-muted px-1.5 text-[10px] font-semibold text-muted-foreground">
                                                {item.badge}
                                            </span>
                                        )}
                                    </button>
                                );
                            })}
                            {isDirty && !isSettingsSection && (
                                <p className="mt-auto hidden rounded-lg border border-amber-500/40 bg-amber-500/10 p-2.5 text-[11px] text-amber-700 md:block dark:text-amber-300">
                                    Tienes cambios de configuración sin guardar. Las reglas se guardan al instante.
                                </p>
                            )}
                        </nav>

                        {/* Contenido */}
                        <main className="min-h-0 flex-1 overflow-y-auto bg-muted/10">
                            {/* GENERAL */}
                            {section === 'general' && (
                                <div className="mx-auto max-w-5xl space-y-5 p-4 sm:p-6">
                                    <SectionCard title="Identidad del Bot" description="Cómo se presenta el asistente y cada cuánto vuelve a saludar.">
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Nombre visible del Bot</Label>
                                                <Input
                                                    value={setting.bot_name}
                                                    onChange={(e) => patchSetting({ bot_name: e.target.value })}
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Repetir bienvenida cada (horas)</Label>
                                                <Input
                                                    type="number"
                                                    min={1}
                                                    max={720}
                                                    value={setting.welcome_cooldown_hours}
                                                    onChange={(e) =>
                                                        patchSetting({ welcome_cooldown_hours: Number(e.target.value) || 24 })
                                                    }
                                                />
                                            </div>
                                        </div>
                                    </SectionCard>

                                    <div className="grid grid-cols-1 gap-5 lg:grid-cols-5">
                                        <div className="lg:col-span-3">
                                            <SectionCard title="Mensaje de bienvenida" description="Se envía en el primer mensaje o al escribir “hola” / “menu”.">
                                                <div className="flex flex-wrap gap-1.5">
                                                    {TEMPLATE_VARIABLES.map((v) => (
                                                        <button
                                                            key={v}
                                                            type="button"
                                                            onClick={() => insertVariable(v)}
                                                            className="rounded-md border bg-muted/50 px-2 py-0.5 font-mono text-[11px] hover:bg-muted"
                                                        >
                                                            {v}
                                                        </button>
                                                    ))}
                                                </div>
                                                <Textarea
                                                    ref={welcomeRef}
                                                    value={setting.welcome_message}
                                                    onChange={(e) => patchSetting({ welcome_message: e.target.value })}
                                                    rows={6}
                                                    className="text-sm"
                                                />
                                                <p className="text-[11px] text-muted-foreground">
                                                    Usa *texto* para negrita y _texto_ para cursiva (formato WhatsApp). El menú se agrega automáticamente debajo.
                                                </p>
                                            </SectionCard>
                                        </div>
                                        <div className="lg:col-span-2">
                                            <SectionCard title="Vista previa" description="Así lo verá el cliente en WhatsApp.">
                                                <div className="rounded-lg bg-[#efeae2] p-3 dark:bg-[#0b141a]">
                                                    <div className="max-w-[90%] rounded-lg rounded-tl-none bg-white px-3 py-2 text-[13px] whitespace-pre-wrap text-neutral-900 shadow-sm dark:bg-[#202c33] dark:text-neutral-100">
                                                        {(setting.welcome_message || '')
                                                            .replaceAll('{{nombre}}', 'María')
                                                            .replaceAll('{{empresa}}', 'Tu Taller')
                                                            .replaceAll('{{sucursal}}', 'Sucursal Centro')
                                                            .replaceAll('{{horario}}', `${setting.working_hours_start} - ${setting.working_hours_end}`)
                                                            .replaceAll('{{direccion}}', 'Av. Principal')}
                                                        {menuOptions.length > 0 && '\n\n'}
                                                        {menuOptions
                                                            .filter((o) => o.key && o.label)
                                                            .map((o) => `${o.key}. ${o.label}`)
                                                            .join('\n')}
                                                    </div>
                                                </div>
                                            </SectionCard>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {/* MENÚ */}
                            {section === 'menu' && (
                                <div className="mx-auto max-w-5xl space-y-5 p-4 sm:p-6">
                                    <SectionCard
                                        title="Opciones del menú"
                                        description={`El cliente responde con la tecla de la opción. Máximo ${MAX_MENU_OPTIONS} opciones.`}
                                        action={
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="h-8 gap-1.5 text-xs"
                                                disabled={menuOptions.length >= MAX_MENU_OPTIONS}
                                                onClick={addMenuOption}
                                            >
                                                <Plus className="size-3.5" />
                                                Agregar opción
                                            </Button>
                                        }
                                    >
                                        {menuOptions.length === 0 ? (
                                            <p className="py-6 text-center text-sm text-muted-foreground">
                                                No hay opciones. Agrega al menos una para mostrar el menú.
                                            </p>
                                        ) : (
                                            <div className="space-y-3">
                                                {menuOptions.map((opt, idx) => (
                                                    <div key={idx} className="rounded-lg border bg-background p-3">
                                                        <div className="grid grid-cols-12 items-end gap-3">
                                                            <div className="col-span-3 space-y-1 sm:col-span-1">
                                                                <Label className="text-[11px]">Tecla</Label>
                                                                <Input
                                                                    value={opt.key}
                                                                    maxLength={10}
                                                                    onChange={(e) => updateMenuOption(idx, { key: e.target.value })}
                                                                    className="text-center font-semibold"
                                                                />
                                                            </div>
                                                            <div className="col-span-9 space-y-1 sm:col-span-5">
                                                                <Label className="text-[11px]">Texto de la opción</Label>
                                                                <Input
                                                                    value={opt.label}
                                                                    maxLength={120}
                                                                    onChange={(e) => updateMenuOption(idx, { label: e.target.value })}
                                                                    placeholder="Ej. Estado de mi reparación"
                                                                />
                                                            </div>
                                                            <div className="col-span-8 space-y-1 sm:col-span-4">
                                                                <Label className="text-[11px]">Acción</Label>
                                                                <Select
                                                                    value={opt.action_type}
                                                                    onValueChange={(v) => updateMenuOption(idx, { action_type: v as BotActionType })}
                                                                >
                                                                    <SelectTrigger>
                                                                        <SelectValue />
                                                                    </SelectTrigger>
                                                                    <SelectContent>
                                                                        {Object.entries(ACTION_META).map(([k, meta]) => (
                                                                            <SelectItem key={k} value={k}>
                                                                                {meta.label}
                                                                            </SelectItem>
                                                                        ))}
                                                                    </SelectContent>
                                                                </Select>
                                                            </div>
                                                            <div className="col-span-4 flex justify-end gap-1 sm:col-span-2">
                                                                <Button
                                                                    type="button"
                                                                    size="icon"
                                                                    variant="ghost"
                                                                    className="size-9"
                                                                    disabled={idx === 0}
                                                                    onClick={() => moveMenuOption(idx, -1)}
                                                                    title="Subir"
                                                                >
                                                                    <ArrowUp className="size-4" />
                                                                </Button>
                                                                <Button
                                                                    type="button"
                                                                    size="icon"
                                                                    variant="ghost"
                                                                    className="size-9"
                                                                    disabled={idx === menuOptions.length - 1}
                                                                    onClick={() => moveMenuOption(idx, 1)}
                                                                    title="Bajar"
                                                                >
                                                                    <ArrowDown className="size-4" />
                                                                </Button>
                                                                <Button
                                                                    type="button"
                                                                    size="icon"
                                                                    variant="ghost"
                                                                    className="size-9 text-destructive hover:text-destructive"
                                                                    onClick={() => removeMenuOption(idx)}
                                                                    title="Eliminar opción"
                                                                >
                                                                    <Trash2 className="size-4" />
                                                                </Button>
                                                            </div>
                                                        </div>
                                                        <p className="mt-2 text-[11px] text-muted-foreground">
                                                            {ACTION_META[opt.action_type]?.hint}
                                                        </p>
                                                        {(opt.action_type === 'reply' || opt.action_type === 'handoff_human') && (
                                                            <Textarea
                                                                value={opt.response_text ?? ''}
                                                                onChange={(e) => updateMenuOption(idx, { response_text: e.target.value })}
                                                                rows={2}
                                                                className="mt-2 text-sm"
                                                                placeholder={
                                                                    opt.action_type === 'reply'
                                                                        ? 'Texto que responderá el bot al elegir esta opción…'
                                                                        : 'Mensaje opcional al escalar (si lo dejas vacío se usa el mensaje general)…'
                                                                }
                                                            />
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </SectionCard>
                                </div>
                            )}

                            {/* HORARIOS */}
                            {section === 'hours' && (
                                <div className="mx-auto max-w-5xl space-y-5 p-4 sm:p-6">
                                    <SectionCard
                                        title="Respuesta fuera de horario"
                                        description="Avisa cuando escriben fuera de horario. La consulta de reparaciones sigue disponible 24/7."
                                        action={
                                            <Switch
                                                checked={setting.off_hours_enabled}
                                                onCheckedChange={(v) => patchSetting({ off_hours_enabled: v })}
                                            />
                                        }
                                    >
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Hora de apertura</Label>
                                                <Input
                                                    type="time"
                                                    value={setting.working_hours_start}
                                                    onChange={(e) => patchSetting({ working_hours_start: e.target.value })}
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Hora de cierre</Label>
                                                <Input
                                                    type="time"
                                                    value={setting.working_hours_end}
                                                    onChange={(e) => patchSetting({ working_hours_end: e.target.value })}
                                                />
                                            </div>
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label className="text-xs">Días de atención</Label>
                                            <div className="flex flex-wrap gap-1.5">
                                                {WEEK_DAYS.map((d) => {
                                                    const active = setting.working_days.includes(d.day);

                                                    return (
                                                        <button
                                                            key={d.day}
                                                            type="button"
                                                            onClick={() => toggleWorkingDay(d.day)}
                                                            className={cn(
                                                                'h-9 min-w-14 rounded-lg border px-3 text-xs font-semibold transition-colors',
                                                                active
                                                                    ? 'border-primary bg-primary text-primary-foreground'
                                                                    : 'bg-background text-muted-foreground hover:bg-muted',
                                                            )}
                                                        >
                                                            {d.label}
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label className="text-xs">Mensaje fuera de horario</Label>
                                            <Textarea
                                                value={setting.off_hours_message}
                                                onChange={(e) => patchSetting({ off_hours_message: e.target.value })}
                                                rows={4}
                                                className="text-sm"
                                                disabled={!setting.off_hours_enabled}
                                            />
                                        </div>
                                    </SectionCard>
                                </div>
                            )}

                            {/* ASESOR Y ANTI-SPAM */}
                            {section === 'handoff' && (
                                <div className="mx-auto max-w-5xl space-y-5 p-4 sm:p-6">
                                    <SectionCard title="Traspaso a asesor humano" description="Cuando un asesor responde, el bot se pausa automáticamente en ese chat.">
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Pausa del bot tras respuesta humana (min)</Label>
                                                <Input
                                                    type="number"
                                                    min={5}
                                                    value={setting.human_pause_minutes}
                                                    onChange={(e) => patchSetting({ human_pause_minutes: Number(e.target.value) || 720 })}
                                                />
                                            </div>
                                            <div className="space-y-1.5 sm:col-span-2">
                                                <Label className="text-xs">Mensaje al escalar con un asesor</Label>
                                                <Input
                                                    value={setting.handoff_message}
                                                    onChange={(e) => patchSetting({ handoff_message: e.target.value })}
                                                />
                                            </div>
                                        </div>
                                    </SectionCard>

                                    <SectionCard title="Escudo anti-bucle" description="Evita que el bot responda demasiado seguido al mismo cliente.">
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Máximo de respuestas del bot por hora</Label>
                                                <Input
                                                    type="number"
                                                    min={1}
                                                    value={setting.max_bot_replies_per_hour}
                                                    onChange={(e) => patchSetting({ max_bot_replies_per_hour: Number(e.target.value) || 12 })}
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Espera mínima entre respuestas (seg)</Label>
                                                <Input
                                                    type="number"
                                                    min={0}
                                                    value={setting.reply_cooldown_seconds}
                                                    onChange={(e) => patchSetting({ reply_cooldown_seconds: Number(e.target.value) || 0 })}
                                                />
                                            </div>
                                        </div>
                                    </SectionCard>

                                    <SectionCard
                                        title="Pregunta de aclaración"
                                        description="Se envía cuando ninguna opción o regla coincide. Si el siguiente mensaje tampoco se reconoce, el bot deriva la conversación a un asesor."
                                        action={
                                            <Switch
                                                checked={setting.fallback_enabled}
                                                onCheckedChange={(v) => patchSetting({ fallback_enabled: v })}
                                            />
                                        }
                                    >
                                        <Textarea
                                            value={setting.fallback_message}
                                            onChange={(e) => patchSetting({ fallback_message: e.target.value })}
                                            rows={3}
                                            className="text-sm"
                                            disabled={!setting.fallback_enabled}
                                        />
                                        <p className="text-xs text-muted-foreground">
                                            Conviene pedir un detalle concreto y ofrecer opciones breves. La derivación usa el mensaje configurado arriba.
                                        </p>
                                    </SectionCard>
                                </div>
                            )}

                            {/* SEGUIMIENTOS Y CSAT */}
                            {section === 'followups' && (
                                <div className="mx-auto max-w-5xl space-y-5 p-4 sm:p-6">
                                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card px-5 py-4">
                                        <div className="space-y-0.5">
                                            <h3 className="text-sm font-semibold">
                                                Automatizaciones por tiempo y post-venta
                                            </h3>
                                            <p className="text-xs text-muted-foreground">
                                                Se ejecutan automáticamente cada hora desde el programador de tareas (o manualmente con el botón derecho). Cada orden recibe cada aviso como máximo una vez.
                                            </p>
                                        </div>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="h-8 gap-1.5 text-xs"
                                            disabled={runningFollowups || isDirty}
                                            onClick={handleRunFollowupsNow}
                                            title={
                                                isDirty
                                                    ? 'Guarda los cambios antes de ejecutar'
                                                    : 'Buscar órdenes elegibles y enviar recordatorios pendientes ahora'
                                            }
                                        >
                                            {runningFollowups ? (
                                                <Loader2 className="size-3.5 animate-spin" />
                                            ) : (
                                                <Play className="size-3.5" />
                                            )}
                                            Ejecutar ahora
                                        </Button>
                                    </div>

                                    <SectionCard
                                        title="1. Recordatorio de presupuestos sin respuesta"
                                        description="Avisa al cliente si su orden sigue en Confirmación de Presupuesto sin aprobar ni rechazar."
                                        action={
                                            <Switch
                                                checked={Boolean(setting.budget_reminder_enabled)}
                                                onCheckedChange={(v) =>
                                                    patchSetting({ budget_reminder_enabled: v })
                                                }
                                            />
                                        }
                                    >
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Enviar después de (horas)</Label>
                                                <Input
                                                    type="number"
                                                    min={1}
                                                    max={720}
                                                    value={setting.budget_reminder_hours ?? 24}
                                                    onChange={(e) =>
                                                        patchSetting({
                                                            budget_reminder_hours:
                                                                Number(e.target.value) || 24,
                                                        })
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5 sm:col-span-2">
                                                <Label className="text-xs">
                                                    Variables disponibles: {'{{nombre}}'}, {'{{orden}}'}, {'{{equipo}}'}, {'{{monto}}'}, {'{{tracking_url}}'}
                                                </Label>
                                                <Textarea
                                                    value={setting.budget_reminder_message ?? ''}
                                                    onChange={(e) =>
                                                        patchSetting({
                                                            budget_reminder_message: e.target.value,
                                                        })
                                                    }
                                                    rows={3}
                                                    className="text-sm"
                                                    disabled={!setting.budget_reminder_enabled}
                                                />
                                            </div>
                                        </div>
                                    </SectionCard>

                                    <SectionCard
                                        title="2. Recordatorio de equipos listos sin retirar"
                                        description="Recuerda al cliente pasar por su equipo cuando lleva varios días en Listo para Entregar."
                                        action={
                                            <Switch
                                                checked={Boolean(setting.pickup_reminder_enabled)}
                                                onCheckedChange={(v) =>
                                                    patchSetting({ pickup_reminder_enabled: v })
                                                }
                                            />
                                        }
                                    >
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Enviar después de (días)</Label>
                                                <Input
                                                    type="number"
                                                    min={1}
                                                    max={90}
                                                    value={setting.pickup_reminder_days ?? 3}
                                                    onChange={(e) =>
                                                        patchSetting({
                                                            pickup_reminder_days:
                                                                Number(e.target.value) || 3,
                                                        })
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5 sm:col-span-2">
                                                <Label className="text-xs">Mensaje de recordatorio de retiro</Label>
                                                <Textarea
                                                    value={setting.pickup_reminder_message ?? ''}
                                                    onChange={(e) =>
                                                        patchSetting({
                                                            pickup_reminder_message: e.target.value,
                                                        })
                                                    }
                                                    rows={3}
                                                    className="text-sm"
                                                    disabled={!setting.pickup_reminder_enabled}
                                                />
                                            </div>
                                        </div>
                                    </SectionCard>

                                    <SectionCard
                                        title="3. Encuesta de satisfacción post-entrega (1 a 5 ⭐)"
                                        description="Envía una encuesta automática tras entregar la reparación y registra la calificación por técnico y sucursal."
                                        action={
                                            <Switch
                                                checked={Boolean(setting.csat_enabled)}
                                                onCheckedChange={(v) => patchSetting({ csat_enabled: v })}
                                            />
                                        }
                                    >
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Enviar tras entrega (horas)</Label>
                                                <Input
                                                    type="number"
                                                    min={1}
                                                    max={336}
                                                    value={setting.csat_delay_hours ?? 24}
                                                    onChange={(e) =>
                                                        patchSetting({
                                                            csat_delay_hours:
                                                                Number(e.target.value) || 24,
                                                        })
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5 sm:col-span-2">
                                                <Label className="text-xs">Mensaje de encuesta (el cliente responde 1–5)</Label>
                                                <Textarea
                                                    value={setting.csat_message ?? ''}
                                                    onChange={(e) =>
                                                        patchSetting({ csat_message: e.target.value })
                                                    }
                                                    rows={3}
                                                    className="text-sm"
                                                    disabled={!setting.csat_enabled}
                                                />
                                            </div>
                                        </div>
                                    </SectionCard>

                                    {/* Resumen de métricas CSAT */}
                                    <SectionCard
                                        title="Resultados de satisfacción (CSAT) y envíos"
                                        description="Calificaciones capturadas automáticamente desde WhatsApp vinculadas a tus técnicos y sucursales."
                                    >
                                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                            <div className="rounded-xl border bg-background p-3.5">
                                                <p className="text-[11px] text-muted-foreground">
                                                    Promedio general
                                                </p>
                                                <p className="mt-1 flex items-center gap-1.5 text-xl font-bold">
                                                    <Star className="size-5 fill-amber-400 text-amber-400" />
                                                    <span>
                                                        {csatSummary?.total_responses
                                                            ? `${csatSummary.average_rating} / 5`
                                                            : '—'}
                                                    </span>
                                                </p>
                                            </div>
                                            <div className="rounded-xl border bg-background p-3.5">
                                                <p className="text-[11px] text-muted-foreground">
                                                    Encuestas respondidas
                                                </p>
                                                <p className="mt-1 text-xl font-bold tabular-nums">
                                                    {csatSummary?.total_responses ?? 0}
                                                </p>
                                            </div>
                                            <div className="rounded-xl border bg-background p-3.5">
                                                <p className="text-[11px] text-muted-foreground">
                                                    Recordatorios enviados
                                                </p>
                                                <p className="mt-1 text-xl font-bold tabular-nums">
                                                    {(csatSummary?.followups_sent.budget_reminder ?? 0) +
                                                        (csatSummary?.followups_sent.pickup_reminder ?? 0)}
                                                </p>
                                                {(csatSummary?.followups_failed ?? 0) > 0 && (
                                                    <p className="mt-1 text-[10px] text-destructive">
                                                        {csatSummary?.followups_failed} por revisar
                                                    </p>
                                                )}
                                            </div>
                                            <div className="rounded-xl border bg-background p-3.5">
                                                <p className="text-[11px] text-muted-foreground">
                                                    Encuestas enviadas
                                                </p>
                                                <p className="mt-1 text-xl font-bold tabular-nums">
                                                    {csatSummary?.followups_sent.csat_survey ?? 0}
                                                </p>
                                            </div>
                                        </div>

                                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                            <div className="space-y-2 rounded-xl border bg-background p-3.5">
                                                <p className="text-xs font-semibold">Calidad por Técnico</p>
                                                {csatSummary?.by_technician?.length ? (
                                                    <div className="space-y-1.5">
                                                        {csatSummary.by_technician.map((tech) => (
                                                            <div
                                                                key={tech.tecnico_id}
                                                                className="flex items-center justify-between text-xs"
                                                            >
                                                                <span className="truncate font-medium">
                                                                    {tech.nombre}
                                                                </span>
                                                                <span className="flex items-center gap-1.5 tabular-nums">
                                                                    <Star className="size-3.5 fill-amber-400 text-amber-400" />
                                                                    <strong>{tech.average}</strong>
                                                                    <span className="text-muted-foreground">
                                                                        ({tech.count})
                                                                    </span>
                                                                </span>
                                                            </div>
                                                        ))}
                                                    </div>
                                                ) : (
                                                    <p className="text-xs text-muted-foreground">
                                                        Sin calificaciones asociadas a técnicos aún.
                                                    </p>
                                                )}
                                            </div>

                                            <div className="space-y-2 rounded-xl border bg-background p-3.5">
                                                <p className="text-xs font-semibold">Calidad por Sucursal</p>
                                                {csatSummary?.by_branch?.length ? (
                                                    <div className="space-y-1.5">
                                                        {csatSummary.by_branch.map((branch) => (
                                                            <div
                                                                key={branch.sucursal_id}
                                                                className="flex items-center justify-between text-xs"
                                                            >
                                                                <span className="truncate font-medium">
                                                                    {branch.nombre}
                                                                </span>
                                                                <span className="flex items-center gap-1.5 tabular-nums">
                                                                    <Star className="size-3.5 fill-amber-400 text-amber-400" />
                                                                    <strong>{branch.average}</strong>
                                                                    <span className="text-muted-foreground">
                                                                        ({branch.count})
                                                                    </span>
                                                                </span>
                                                            </div>
                                                        ))}
                                                    </div>
                                                ) : (
                                                    <p className="text-xs text-muted-foreground">
                                                        Sin calificaciones asociadas a sucursales aún.
                                                    </p>
                                                )}
                                            </div>
                                        </div>

                                        {Boolean(csatSummary?.recent?.length) && (
                                            <div className="space-y-2">
                                                <p className="text-xs font-semibold">
                                                    Últimas respuestas de clientes
                                                </p>
                                                <div className="space-y-1.5">
                                                    {csatSummary?.recent.map((item) => (
                                                        <div
                                                            key={item.id}
                                                            className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-background px-3 py-2 text-xs"
                                                        >
                                                            <div className="min-w-0 space-y-0.5">
                                                                <div className="flex items-center gap-2">
                                                                    <span className="font-semibold">
                                                                        #{item.numero_orden}
                                                                    </span>
                                                                    {item.tecnico_nombre && (
                                                                        <span className="text-muted-foreground">
                                                                            · {item.tecnico_nombre}
                                                                        </span>
                                                                    )}
                                                                    {item.sucursal_nombre && (
                                                                        <span className="text-muted-foreground">
                                                                            · {item.sucursal_nombre}
                                                                        </span>
                                                                    )}
                                                                </div>
                                                                {item.comment && (
                                                                    <p className="text-muted-foreground">
                                                                        &ldquo;{item.comment}&rdquo;
                                                                    </p>
                                                                )}
                                                            </div>
                                                            <Badge
                                                                variant={
                                                                    item.rating >= 4
                                                                        ? 'default'
                                                                        : 'destructive'
                                                                }
                                                                className="gap-1 text-xs"
                                                            >
                                                                <Star className="size-3 fill-current" />
                                                                {item.rating}/5
                                                            </Badge>
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        )}
                                    </SectionCard>
                                </div>
                            )}

                            {/* EQUIPO Y SLA */}
                            {section === 'team' && (
                                <div className="mx-auto max-w-5xl space-y-5 p-4 sm:p-6">
                                    <SectionCard
                                        title="Auto-asignación automática (Round-Robin por sucursal)"
                                        description="Distribuye equitativamente cada conversación nueva sin asignar entre los asesores de la sucursal en lugar de dejarlas en Sin asignar."
                                        action={
                                            <Switch
                                                checked={Boolean(setting.auto_assign_enabled)}
                                                onCheckedChange={(v) =>
                                                    patchSetting({ auto_assign_enabled: v })
                                                }
                                            />
                                        }
                                    >
                                        <div className="space-y-3">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <div className="space-y-0.5">
                                                    <Label className="text-xs font-medium">
                                                        Asesores elegibles (opcional)
                                                    </Label>
                                                    <p className="text-xs text-muted-foreground">
                                                        Si no marcas ninguno, rotará automáticamente entre todos los usuarios de la sucursal del chat.
                                                    </p>
                                                </div>
                                                {(setting.auto_assign_agent_ids?.length ?? 0) > 0 && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="ghost"
                                                        className="h-7 px-2 text-xs text-muted-foreground"
                                                        onClick={() =>
                                                            patchSetting({
                                                                auto_assign_agent_ids: [],
                                                            })
                                                        }
                                                    >
                                                        Usar todos por sucursal
                                                    </Button>
                                                )}
                                            </div>

                                            {agents.length === 0 ? (
                                                <p className="rounded-lg border border-dashed p-3 text-xs text-muted-foreground">
                                                    No hay asesores registrados en esta empresa.
                                                </p>
                                            ) : (
                                                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                                    {agents.map((ag) => {
                                                        const selected = (
                                                            setting.auto_assign_agent_ids ?? []
                                                        ).includes(ag.id);
                                                        const branchName = sucursales.find(
                                                            (s) => s.id === ag.sucursal_id,
                                                        )?.nombre;

                                                        return (
                                                            <button
                                                                key={ag.id}
                                                                type="button"
                                                                disabled={!setting.auto_assign_enabled}
                                                                onClick={() =>
                                                                    toggleAutoAssignAgent(ag.id)
                                                                }
                                                                className={cn(
                                                                    'flex items-center justify-between gap-2 rounded-lg border px-3 py-2.5 text-left text-xs transition-colors disabled:opacity-50',
                                                                    selected
                                                                        ? 'border-emerald-500/50 bg-emerald-500/10 text-foreground'
                                                                        : 'bg-background hover:bg-muted/50',
                                                                )}
                                                            >
                                                                <div className="min-w-0">
                                                                    <p className="truncate font-medium">
                                                                        {ag.name}
                                                                    </p>
                                                                    <p className="truncate text-[11px] text-muted-foreground">
                                                                        {branchName || ag.email}
                                                                    </p>
                                                                </div>
                                                                <span
                                                                    className={cn(
                                                                        'flex size-4 shrink-0 items-center justify-center rounded border text-[10px] font-bold',
                                                                        selected
                                                                            ? 'border-emerald-500 bg-emerald-500 text-white'
                                                                            : 'border-border',
                                                                    )}
                                                                >
                                                                    {selected ? '✓' : ''}
                                                                </span>
                                                            </button>
                                                        );
                                                    })}
                                                </div>
                                            )}
                                        </div>
                                    </SectionCard>

                                    <SectionCard
                                        title="Alertas de tiempo de respuesta (SLA)"
                                        description="Resalta automáticamente en la lista de conversaciones los chats que llevan demasiados minutos esperando una respuesta humana."
                                    >
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            <div className="space-y-2 rounded-xl border bg-background p-4">
                                                <div className="flex items-center justify-between gap-2">
                                                    <Label className="text-xs font-semibold">
                                                        Umbral de advertencia (ámbar)
                                                    </Label>
                                                    <span className="inline-flex items-center gap-1 rounded-md bg-amber-500/15 px-2 py-0.5 text-[11px] font-semibold text-amber-700 tabular-nums dark:text-amber-300">
                                                        <Clock className="size-3" />
                                                        {setting.sla_warning_minutes ?? 10}m
                                                    </span>
                                                </div>
                                                <Input
                                                    type="number"
                                                    min={1}
                                                    max={1440}
                                                    value={setting.sla_warning_minutes ?? 10}
                                                    onChange={(e) =>
                                                        patchSetting({
                                                            sla_warning_minutes:
                                                                Number(e.target.value) || 10,
                                                        })
                                                    }
                                                />
                                                <p className="text-[11px] text-muted-foreground">
                                                    Minutos desde el último mensaje del cliente para mostrar la alerta en ámbar.
                                                </p>
                                            </div>

                                            <div className="space-y-2 rounded-xl border bg-background p-4">
                                                <div className="flex items-center justify-between gap-2">
                                                    <Label className="text-xs font-semibold">
                                                        Umbral crítico (rojo)
                                                    </Label>
                                                    <span className="inline-flex items-center gap-1 rounded-md bg-rose-500/15 px-2 py-0.5 text-[11px] font-semibold text-rose-700 tabular-nums dark:text-rose-300">
                                                        <Clock className="size-3" />
                                                        {setting.sla_critical_minutes ?? 30}m
                                                    </span>
                                                </div>
                                                <Input
                                                    type="number"
                                                    min={2}
                                                    max={2880}
                                                    value={setting.sla_critical_minutes ?? 30}
                                                    onChange={(e) =>
                                                        patchSetting({
                                                            sla_critical_minutes:
                                                                Number(e.target.value) || 30,
                                                        })
                                                    }
                                                />
                                                <p className="text-[11px] text-muted-foreground">
                                                    Minutos de espera para escalar el resaltado a rojo urgente.
                                                </p>
                                            </div>
                                        </div>

                                        <p className="text-xs text-muted-foreground">
                                            El contador de SLA se limpia automáticamente en cuanto un asesor humano responde al cliente o marca el chat como Resuelto.
                                        </p>
                                    </SectionCard>
                                </div>
                            )}

                            {/* REGLAS */}
                            {section === 'rules' && (
                                <div className="grid h-full min-h-0 grid-cols-1 lg:grid-cols-[minmax(0,1fr)_480px]">
                                    {/* Lista */}
                                    <div className="flex min-h-0 flex-col border-b lg:border-r lg:border-b-0">
                                        <div className="space-y-3 border-b bg-card px-4 py-3 sm:px-6">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <div>
                                                    <h3 className="text-sm font-semibold">Reglas por palabra clave</h3>
                                                    <p className="text-xs text-muted-foreground">
                                                        {activeRulesCount} activas de {rules.length}. Se evalúan por prioridad (menor número primero).
                                                    </p>
                                                </div>
                                                <Button type="button" size="sm" className="h-8 gap-1.5 text-xs" onClick={startNewRule}>
                                                    <Plus className="size-3.5" />
                                                    Nueva regla
                                                </Button>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-2">
                                                <div className="relative min-w-[200px] flex-1">
                                                    <Search className="absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                                                    <Input
                                                        value={ruleSearch}
                                                        onChange={(e) => setRuleSearch(e.target.value)}
                                                        placeholder="Buscar por nombre, palabra o respuesta…"
                                                        className="pl-8"
                                                    />
                                                </div>
                                                <div className="inline-flex rounded-lg bg-muted p-0.5">
                                                    {(
                                                        [
                                                            ['all', 'Todas'],
                                                            ['active', 'Activas'],
                                                            ['inactive', 'Inactivas'],
                                                        ] as const
                                                    ).map(([key, label]) => (
                                                        <button
                                                            key={key}
                                                            type="button"
                                                            onClick={() => setRuleFilter(key)}
                                                            className={cn(
                                                                'rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                                                ruleFilter === key
                                                                    ? 'bg-background text-foreground shadow-sm'
                                                                    : 'text-muted-foreground',
                                                            )}
                                                        >
                                                            {label}
                                                        </button>
                                                    ))}
                                                </div>
                                            </div>
                                        </div>

                                        <div className="min-h-0 flex-1 space-y-2 overflow-y-auto p-4 sm:px-6">
                                            {filteredRules.length === 0 ? (
                                                <div className="flex flex-col items-center justify-center gap-2 py-16 text-center">
                                                    <Sparkles className="size-8 text-muted-foreground/50" />
                                                    <p className="text-sm font-medium">
                                                        {rules.length === 0 ? 'Aún no tienes reglas personalizadas' : 'Ninguna regla coincide con la búsqueda'}
                                                    </p>
                                                    <p className="max-w-sm text-xs text-muted-foreground">
                                                        {rules.length === 0
                                                            ? 'El menú y las consultas a FixSale ya funcionan solas. Crea reglas para responder preguntas frecuentes como garantía, formas de pago o delivery.'
                                                            : 'Prueba con otro término o cambia el filtro.'}
                                                    </p>
                                                </div>
                                            ) : (
                                                filteredRules.map((r) => {
                                                    const isEditing = editingRuleId === r.id;

                                                    return (
                                                        <div
                                                            key={r.id}
                                                            className={cn(
                                                                'group rounded-lg border bg-card p-3 transition-colors',
                                                                isEditing ? 'border-primary ring-1 ring-primary/30' : 'hover:border-foreground/20',
                                                                !r.is_active && 'opacity-60',
                                                            )}
                                                        >
                                                            <div className="flex items-start gap-3">
                                                                <button
                                                                    type="button"
                                                                    onClick={() => startEditRule(r)}
                                                                    className="min-w-0 flex-1 space-y-1.5 text-left"
                                                                >
                                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                                        <span className="rounded bg-muted px-1.5 py-0.5 font-mono text-[10px] text-muted-foreground">
                                                                            #{r.priority}
                                                                        </span>
                                                                        <span className="text-sm font-semibold">{r.name}</span>
                                                                        {r.tag && (
                                                                            <span
                                                                                className="rounded px-1.5 py-0.5 text-[10px] text-white"
                                                                                style={{ backgroundColor: r.tag.color }}
                                                                            >
                                                                                {r.tag.name}
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                    <div className="flex flex-wrap items-center gap-1">
                                                                        <Badge variant="outline" className="text-[10px]">
                                                                            {MATCH_META[r.match_type]?.label}
                                                                        </Badge>
                                                                        {r.keywords.slice(0, 6).map((k) => (
                                                                            <span
                                                                                key={k}
                                                                                className="rounded-md bg-primary/10 px-1.5 py-0.5 text-[11px] text-primary"
                                                                            >
                                                                                {k}
                                                                            </span>
                                                                        ))}
                                                                        {r.keywords.length > 6 && (
                                                                            <span className="text-[11px] text-muted-foreground">
                                                                                +{r.keywords.length - 6}
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                    <p className="line-clamp-1 text-xs text-muted-foreground">
                                                                        <span className="font-medium text-foreground/80">
                                                                            {ACTION_META[r.action_type]?.label}
                                                                        </span>
                                                                        {r.response_text ? ` — ${r.response_text}` : ''}
                                                                    </p>
                                                                    <p className="text-[10px] text-muted-foreground">
                                                                        {r.hits_count} usos
                                                                        {r.assigned_user ? ` · asigna a ${r.assigned_user.name}` : ''}
                                                                    </p>
                                                                </button>
                                                                <div className="flex shrink-0 flex-col items-end gap-2">
                                                                    <Switch checked={r.is_active} onCheckedChange={() => handleToggleRule(r)} />
                                                                    {confirmDeleteId === r.id ? (
                                                                        <div className="flex items-center gap-1">
                                                                            <Button
                                                                                type="button"
                                                                                size="sm"
                                                                                variant="destructive"
                                                                                className="h-7 px-2 text-[11px]"
                                                                                onClick={() => handleDeleteRule(r.id)}
                                                                            >
                                                                                Eliminar
                                                                            </Button>
                                                                            <Button
                                                                                type="button"
                                                                                size="sm"
                                                                                variant="ghost"
                                                                                className="h-7 px-2 text-[11px]"
                                                                                onClick={() => setConfirmDeleteId(null)}
                                                                            >
                                                                                No
                                                                            </Button>
                                                                        </div>
                                                                    ) : (
                                                                        <div className="flex items-center gap-0.5 opacity-100 transition-opacity lg:opacity-0 lg:group-hover:opacity-100">
                                                                            <Button
                                                                                type="button"
                                                                                size="icon"
                                                                                variant="ghost"
                                                                                className="size-7"
                                                                                title="Probar en simulador"
                                                                                onClick={() => testRuleInSimulator(r.keywords[0] ?? r.name)}
                                                                            >
                                                                                <Play className="size-3.5" />
                                                                            </Button>
                                                                            <Button
                                                                                type="button"
                                                                                size="icon"
                                                                                variant="ghost"
                                                                                className="size-7"
                                                                                title="Editar"
                                                                                onClick={() => startEditRule(r)}
                                                                            >
                                                                                <Pencil className="size-3.5" />
                                                                            </Button>
                                                                            <Button
                                                                                type="button"
                                                                                size="icon"
                                                                                variant="ghost"
                                                                                className="size-7"
                                                                                title="Duplicar"
                                                                                onClick={() => duplicateRule(r)}
                                                                            >
                                                                                <Copy className="size-3.5" />
                                                                            </Button>
                                                                            <Button
                                                                                type="button"
                                                                                size="icon"
                                                                                variant="ghost"
                                                                                className="size-7 text-destructive hover:text-destructive"
                                                                                title="Eliminar"
                                                                                onClick={() => setConfirmDeleteId(r.id)}
                                                                            >
                                                                                <Trash2 className="size-3.5" />
                                                                            </Button>
                                                                        </div>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    );
                                                })
                                            )}
                                        </div>
                                    </div>

                                    {/* Formulario */}
                                    <form onSubmit={handleSubmitRule} className="flex min-h-0 flex-col bg-card">
                                        <div className="flex items-center justify-between gap-2 border-b px-5 py-3">
                                            <div>
                                                <h3 className="text-sm font-semibold">
                                                    {editingRuleId !== null ? 'Editar regla' : 'Nueva regla'}
                                                </h3>
                                                <p className="text-xs text-muted-foreground">
                                                    {editingRuleId !== null
                                                        ? 'Los cambios se aplican al guardar la regla.'
                                                        : 'Define cuándo se dispara y qué hace el bot.'}
                                                </p>
                                            </div>
                                            {editingRuleId !== null && (
                                                <Button type="button" size="sm" variant="ghost" className="h-8 text-xs" onClick={startNewRule}>
                                                    Cancelar
                                                </Button>
                                            )}
                                        </div>

                                        <div className="min-h-0 flex-1 space-y-5 overflow-y-auto p-5">
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">Nombre de la regla</Label>
                                                <Input
                                                    value={ruleForm.name}
                                                    maxLength={120}
                                                    onChange={(e) => setRuleForm({ ...ruleForm, name: e.target.value })}
                                                    placeholder="Ej. Garantía de reparaciones"
                                                />
                                            </div>

                                            <div className="space-y-2 rounded-lg border p-3">
                                                <p className="flex items-center gap-1.5 text-xs font-semibold">
                                                    <span className="flex size-5 items-center justify-center rounded-full bg-primary/15 text-[10px] text-primary">1</span>
                                                    Cuando el cliente escriba…
                                                </p>
                                                <KeywordInput
                                                    value={ruleForm.keywords}
                                                    onChange={(keywords) => setRuleForm({ ...ruleForm, keywords })}
                                                />
                                                <div className="grid grid-cols-4 gap-1 rounded-lg bg-muted p-0.5">
                                                    {(Object.keys(MATCH_META) as BotMatchType[]).map((mt) => (
                                                        <button
                                                            key={mt}
                                                            type="button"
                                                            onClick={() => setRuleForm({ ...ruleForm, match_type: mt })}
                                                            className={cn(
                                                                'rounded-md px-2 py-1 text-xs font-medium transition-colors',
                                                                ruleForm.match_type === mt
                                                                    ? 'bg-background text-foreground shadow-sm'
                                                                    : 'text-muted-foreground hover:text-foreground',
                                                            )}
                                                        >
                                                            {MATCH_META[mt].label}
                                                        </button>
                                                    ))}
                                                </div>
                                                <p className="text-[11px] text-muted-foreground">{MATCH_META[ruleForm.match_type].hint}</p>
                                            </div>

                                            <div className="space-y-2 rounded-lg border p-3">
                                                <p className="flex items-center gap-1.5 text-xs font-semibold">
                                                    <span className="flex size-5 items-center justify-center rounded-full bg-primary/15 text-[10px] text-primary">2</span>
                                                    …el bot debe
                                                </p>
                                                <Select
                                                    value={ruleForm.action_type}
                                                    onValueChange={(v) => setRuleForm({ ...ruleForm, action_type: v as BotActionType })}
                                                >
                                                    <SelectTrigger>
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {Object.entries(ACTION_META).map(([k, meta]) => (
                                                            <SelectItem key={k} value={k}>
                                                                {meta.label}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                                <p className="text-[11px] text-muted-foreground">{ACTION_META[ruleForm.action_type].hint}</p>
                                                {needsResponseText && (
                                                    <div className="space-y-1.5 pt-1">
                                                        <Label className="text-xs">
                                                            {ruleForm.action_type === 'reply' ? 'Texto de respuesta' : 'Mensaje al escalar (opcional)'}
                                                        </Label>
                                                        <Textarea
                                                            value={ruleForm.response_text}
                                                            onChange={(e) => setRuleForm({ ...ruleForm, response_text: e.target.value })}
                                                            rows={5}
                                                            maxLength={4000}
                                                            placeholder="Hola {{nombre}}, todas nuestras reparaciones tienen 90 días de garantía…"
                                                            className="text-sm"
                                                        />
                                                        <p className="text-right text-[10px] text-muted-foreground">
                                                            {ruleForm.response_text.length}/4000 · admite {'{{nombre}}'}, {'{{empresa}}'}, {'{{sucursal}}'}
                                                        </p>
                                                    </div>
                                                )}
                                            </div>

                                            <div className="space-y-3 rounded-lg border p-3">
                                                <p className="flex items-center gap-1.5 text-xs font-semibold">
                                                    <span className="flex size-5 items-center justify-center rounded-full bg-primary/15 text-[10px] text-primary">3</span>
                                                    Organización (opcional)
                                                </p>
                                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                    <div className="space-y-1.5">
                                                        <Label className="text-[11px]">Etiquetar conversación</Label>
                                                        <Select
                                                            value={ruleForm.assign_tag_id}
                                                            onValueChange={(v) => setRuleForm({ ...ruleForm, assign_tag_id: v })}
                                                        >
                                                            <SelectTrigger>
                                                                <SelectValue />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                <SelectItem value="none">Sin etiqueta</SelectItem>
                                                                {tags.map((t) => (
                                                                    <SelectItem key={t.id} value={String(t.id)}>
                                                                        {t.name}
                                                                    </SelectItem>
                                                                ))}
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-[11px]">Asignar a agente</Label>
                                                        <Select
                                                            value={ruleForm.assign_user_id}
                                                            onValueChange={(v) => setRuleForm({ ...ruleForm, assign_user_id: v })}
                                                        >
                                                            <SelectTrigger>
                                                                <SelectValue />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                <SelectItem value="none">Sin asignar</SelectItem>
                                                                {agents.map((a) => (
                                                                    <SelectItem key={a.id} value={String(a.id)}>
                                                                        {a.name}
                                                                    </SelectItem>
                                                                ))}
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-[11px]">Prioridad (1 = primero)</Label>
                                                        <Input
                                                            type="number"
                                                            min={1}
                                                            max={999}
                                                            value={ruleForm.priority}
                                                            onChange={(e) => setRuleForm({ ...ruleForm, priority: e.target.value })}
                                                        />
                                                    </div>
                                                    <div className="flex items-end">
                                                        <label className="flex h-9 w-full items-center justify-between rounded-md border px-3 text-xs font-medium">
                                                            Regla activa
                                                            <Switch
                                                                checked={ruleForm.is_active}
                                                                onCheckedChange={(v) => setRuleForm({ ...ruleForm, is_active: v })}
                                                            />
                                                        </label>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div className="flex items-center justify-between gap-2 border-t bg-muted/30 px-5 py-3">
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                className="gap-1.5 text-xs"
                                                disabled={ruleForm.keywords.length === 0}
                                                onClick={() => testRuleInSimulator(ruleForm.keywords[0])}
                                                title={editingRuleId === null ? 'Guarda la regla primero para que el simulador la use' : undefined}
                                            >
                                                <Play className="size-3.5" />
                                                Probar
                                            </Button>
                                            <Button type="submit" size="sm" className="gap-1.5 text-xs" disabled={savingRule}>
                                                {savingRule ? <Loader2 className="size-3.5 animate-spin" /> : <Save className="size-3.5" />}
                                                {editingRuleId !== null ? 'Guardar cambios' : 'Crear regla'}
                                            </Button>
                                        </div>
                                    </form>
                                </div>
                            )}

                            {/* SIMULADOR */}
                            {section === 'simulator' && (
                                <div className="grid h-full min-h-0 grid-cols-1 lg:grid-cols-[320px_minmax(0,1fr)]">
                                    <aside className="space-y-4 border-b bg-card p-5 lg:border-r lg:border-b-0">
                                        <div>
                                            <h3 className="text-sm font-semibold">Simulador en vivo</h3>
                                            <p className="text-xs text-muted-foreground">
                                                Prueba cómo responde el bot con la configuración guardada. No envía nada por WhatsApp ni modifica datos.
                                            </p>
                                        </div>
                                        {isDirty && (
                                            <p className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-2.5 text-[11px] text-amber-700 dark:text-amber-300">
                                                Tienes cambios sin guardar: el simulador usa la última configuración guardada.
                                            </p>
                                        )}
                                        <div className="space-y-1.5">
                                            <Label className="text-xs">Teléfono del cliente (opcional)</Label>
                                            <Input
                                                value={simPhone}
                                                onChange={(e) => setSimPhone(e.target.value)}
                                                placeholder="Ej. 584123334455"
                                            />
                                            <p className="text-[11px] text-muted-foreground">
                                                Usa un teléfono real para probar órdenes y presupuestos existentes.
                                            </p>
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label className="text-xs">Mensajes rápidos</Label>
                                            <div className="flex flex-wrap gap-1.5">
                                                {simPresets.map((preset) => (
                                                    <Button
                                                        key={preset}
                                                        type="button"
                                                        size="sm"
                                                        variant="secondary"
                                                        className="h-7 text-xs"
                                                        disabled={simLoading}
                                                        onClick={() => runSimulation(preset)}
                                                    >
                                                        {preset}
                                                    </Button>
                                                ))}
                                            </div>
                                        </div>
                                        <div className="flex items-center justify-between rounded-lg border px-3 py-2 text-xs">
                                            <span className="text-muted-foreground">Estado del flujo</span>
                                            <Badge variant={simState ? 'default' : 'outline'} className="font-mono text-[10px]">
                                                {simState ?? 'inicio'}
                                            </Badge>
                                        </div>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            className="w-full gap-1.5 text-xs"
                                            onClick={() => {
                                                setSimMessages([]);
                                                setSimState(null);
                                            }}
                                        >
                                            <RotateCcw className="size-3.5" />
                                            Reiniciar conversación
                                        </Button>
                                    </aside>

                                    <div className="flex min-h-[420px] flex-col bg-[#efeae2] dark:bg-[#0b141a]">
                                        <div className="flex items-center gap-2.5 bg-[#008069] px-4 py-2.5 text-white dark:bg-[#202c33]">
                                            <div className="flex size-8 items-center justify-center rounded-full bg-white/20">
                                                <Bot className="size-4" />
                                            </div>
                                            <div className="leading-tight">
                                                <p className="text-sm font-semibold">{setting.bot_name || 'Asistente'}</p>
                                                <p className="text-[11px] opacity-80">{simLoading ? 'escribiendo…' : 'en línea'}</p>
                                            </div>
                                        </div>

                                        <div className="min-h-0 flex-1 space-y-2 overflow-y-auto p-4 sm:px-8">
                                            {simMessages.length === 0 ? (
                                                <div className="flex h-full flex-col items-center justify-center gap-2 text-center">
                                                    <MessageSquareText className="size-8 text-neutral-500/60" />
                                                    <p className="max-w-xs text-xs text-neutral-600 dark:text-neutral-400">
                                                        Escribe un mensaje como si fueras el cliente o usa un mensaje rápido de la izquierda.
                                                    </p>
                                                </div>
                                            ) : (
                                                simMessages.map((m) =>
                                                    m.from === 'note' ? (
                                                        <div key={m.id} className="flex justify-center">
                                                            <p className="max-w-md rounded-lg bg-amber-100 px-3 py-1.5 text-center text-[11px] whitespace-pre-wrap text-amber-900 shadow-sm dark:bg-amber-900/40 dark:text-amber-100">
                                                                {m.text}
                                                            </p>
                                                        </div>
                                                    ) : (
                                                        <div key={m.id} className={cn('flex', m.from === 'user' ? 'justify-end' : 'justify-start')}>
                                                            <div
                                                                className={cn(
                                                                    'max-w-[75%] rounded-lg px-3 py-2 text-[13px] whitespace-pre-wrap shadow-sm',
                                                                    m.from === 'user'
                                                                        ? 'rounded-tr-none bg-[#d9fdd3] text-neutral-900 dark:bg-[#005c4b] dark:text-neutral-100'
                                                                        : 'rounded-tl-none bg-white text-neutral-900 dark:bg-[#202c33] dark:text-neutral-100',
                                                                )}
                                                            >
                                                                {m.text}
                                                                {m.meta && <p className="mt-1 text-[10px] opacity-60">{m.meta}</p>}
                                                            </div>
                                                        </div>
                                                    ),
                                                )
                                            )}
                                            <div ref={simEndRef} />
                                        </div>

                                        <form
                                            className="flex items-center gap-2 bg-[#f0f2f5] px-3 py-2.5 dark:bg-[#202c33]"
                                            onSubmit={(e) => {
                                                e.preventDefault();
                                                runSimulation();
                                            }}
                                        >
                                            <Input
                                                value={simInput}
                                                onChange={(e) => setSimInput(e.target.value)}
                                                placeholder="Escribe un mensaje del cliente…"
                                                className="rounded-full border-0 bg-white dark:bg-[#2a3942]"
                                            />
                                            <Button
                                                type="submit"
                                                size="icon"
                                                className="shrink-0 rounded-full bg-[#008069] hover:bg-[#006e5a]"
                                                disabled={simLoading || !simInput.trim()}
                                            >
                                                {simLoading ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />}
                                            </Button>
                                        </form>
                                    </div>
                                </div>
                            )}
                        </main>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
