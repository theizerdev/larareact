import { Bot, Play, Plus, Save, Send, Shield, Sparkles, Trash2 } from 'lucide-react';
import React, { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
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
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import type {
    BotActionType,
    BotMatchType,
    CrmAgent,
    CrmBotRuleRecord,
    CrmBotSettingRecord,
    CrmBotSimulationResult,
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
}

const ACTION_LABELS: Record<BotActionType, string> = {
    reply: 'Responder texto fijo',
    repair_status: 'Consultar Reparación FixSale',
    catalog_search: 'Buscar Catálogo (Servicios/Productos)',
    branch_info: 'Info y Horario de Sucursal',
    lead_capture: 'Pre-cotización guiada (Lead Capture)',
    handoff_human: 'Escalar a Asesor Humano',
};

const MATCH_LABELS: Record<BotMatchType, string> = {
    contains: 'Contiene palabra',
    exact: 'Coincidencia exacta',
    starts_with: 'Empieza por',
    regex: 'Expresión regular',
};

const WEEK_DAYS = [
    { day: 1, label: 'L' },
    { day: 2, label: 'M' },
    { day: 3, label: 'X' },
    { day: 4, label: 'J' },
    { day: 5, label: 'V' },
    { day: 6, label: 'S' },
    { day: 7, label: 'D' },
];

interface SimMessage {
    id: number;
    from: 'user' | 'bot' | 'note';
    text: string;
    meta?: string;
}

export default function BotConfigModal({
    open,
    onOpenChange,
    sucursales,
    tags,
    agents,
    csrfToken,
    onBotStatusChanged,
}: BotConfigModalProps) {
    const [setting, setSetting] = useState<CrmBotSettingRecord | null>(null);
    const [rules, setRules] = useState<CrmBotRuleRecord[]>([]);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);

    // Form nueva regla
    const [ruleName, setRuleName] = useState('');
    const [ruleKeywords, setRuleKeywords] = useState('');
    const [ruleMatchType, setRuleMatchType] = useState<BotMatchType>('contains');
    const [ruleActionType, setRuleActionType] = useState<BotActionType>('reply');
    const [ruleResponse, setRuleResponse] = useState('');
    const [ruleTagId, setRuleTagId] = useState<string>('none');
    const [ruleUserId, setRuleUserId] = useState<string>('none');
    const [rulePriority, setRulePriority] = useState('10');

    // Simulador
    const [simPhone, setSimPhone] = useState('');
    const [simInput, setSimInput] = useState('');
    const [simState, setSimState] = useState<string | null>(null);
    const [simMessages, setSimMessages] = useState<SimMessage[]>([]);
    const [simLoading, setSimLoading] = useState(false);

    const loadConfig = useCallback(async () => {
        setLoading(true);
        try {
            const res = await fetch('/admin/crm-inbox/api/bot/config', {
                headers: { Accept: 'application/json' },
            });
            if (res.ok) {
                const json = await res.json();
                setSetting(json.setting);
                setRules(json.rules ?? []);
            }
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        if (open) {
            loadConfig();
        }
    }, [open, loadConfig]);

    const handleSaveConfig = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!setting) return;
        setSaving(true);
        try {
            const res = await fetch('/admin/crm-inbox/api/bot/config', {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify(setting),
            });
            const json = await res.json();
            if (res.ok) {
                setSetting(json.setting);
                onBotStatusChanged(Boolean(json.setting?.is_enabled));
                toast.success('Configuración del Bot guardada');
            } else {
                toast.error(json.message || 'No se pudo guardar la configuración');
            }
        } finally {
            setSaving(false);
        }
    };

    const handleCreateRule = async (e: React.FormEvent) => {
        e.preventDefault();
        const kws = ruleKeywords
            .split(',')
            .map((k) => k.trim())
            .filter(Boolean);
        if (!ruleName.trim() || kws.length === 0) return;

        const res = await fetch('/admin/crm-inbox/api/bot/rules', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({
                name: ruleName.trim(),
                keywords: kws,
                match_type: ruleMatchType,
                action_type: ruleActionType,
                response_text: ruleResponse.trim() || null,
                assign_tag_id: ruleTagId === 'none' ? null : Number(ruleTagId),
                assign_user_id: ruleUserId === 'none' ? null : Number(ruleUserId),
                priority: Number(rulePriority) || 10,
                is_active: true,
            }),
        });
        const json = await res.json();
        if (res.ok && json.rule) {
            setRules((prev) => [...prev, json.rule]);
            setRuleName('');
            setRuleKeywords('');
            setRuleResponse('');
            setRuleTagId('none');
            setRuleUserId('none');
            toast.success('Regla creada');
        } else {
            toast.error(json.message || 'Error creando regla');
        }
    };

    const handleToggleRule = async (rule: CrmBotRuleRecord) => {
        const res = await fetch(`/admin/crm-inbox/api/bot/rules/${rule.id}`, {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({ is_active: !rule.is_active }),
        });
        const json = await res.json();
        if (res.ok && json.rule) {
            setRules((prev) => prev.map((r) => (r.id === rule.id ? json.rule : r)));
        }
    };

    const handleDeleteRule = async (id: number) => {
        const res = await fetch(`/admin/crm-inbox/api/bot/rules/${id}`, {
            method: 'DELETE',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
        });
        if (res.ok) {
            setRules((prev) => prev.filter((r) => r.id !== id));
            toast.success('Regla eliminada');
        }
    };

    const runSimulation = async (textToTest?: string) => {
        const msg = (textToTest ?? simInput).trim();
        if (!msg || simLoading) return;
        setSimLoading(true);
        const nextId = Date.now();
        setSimMessages((prev) => [...prev, { id: nextId, from: 'user', text: msg }]);
        if (!textToTest) setSimInput('');

        try {
            const res = await fetch('/admin/crm-inbox/api/bot/simulate', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    message: msg,
                    phone: simPhone.trim() || null,
                    bot_state: simState,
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
        } finally {
            setSimLoading(false);
        }
    };

    const toggleWorkingDay = (day: number) => {
        if (!setting) return;
        const exists = setting.working_days.includes(day);
        const next = exists
            ? setting.working_days.filter((d) => d !== day)
            : [...setting.working_days, day].sort((a, b) => a - b);
        setSetting({ ...setting, working_days: next });
    };

    const updateMenuOption = (idx: number, field: string, value: string) => {
        if (!setting) return;
        const copy = [...(setting.menu_options ?? [])];
        copy[idx] = { ...copy[idx], [field]: value };
        setSetting({ ...setting, menu_options: copy });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-w-4xl max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <Bot className="size-5 text-emerald-500" />
                        Bot & Automatizaciones CRMInbox
                    </DialogTitle>
                    <DialogDescription>
                        Configura bienvenida, menú interactivo conectado a FixSale, horarios de atención, reglas por palabras clave y simulador en vivo.
                    </DialogDescription>
                </DialogHeader>

                {loading || !setting ? (
                    <div className="py-8 text-center text-xs text-muted-foreground">
                        Cargando configuración del Bot...
                    </div>
                ) : (
                    <Tabs defaultValue="general" className="space-y-4">
                        <TabsList className="grid w-full grid-cols-3">
                            <TabsTrigger value="general" className="gap-1.5 text-xs">
                                <Bot className="size-3.5" />
                                General & Horarios
                            </TabsTrigger>
                            <TabsTrigger value="rules" className="gap-1.5 text-xs">
                                <Sparkles className="size-3.5" />
                                Reglas ({rules.length})
                            </TabsTrigger>
                            <TabsTrigger value="simulator" className="gap-1.5 text-xs">
                                <Play className="size-3.5" />
                                Simulador en Vivo
                            </TabsTrigger>
                        </TabsList>

                        {/* TAB 1: CONFIGURACIÓN GENERAL */}
                        <TabsContent value="general">
                            <form onSubmit={handleSaveConfig} className="space-y-4">
                                <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 bg-muted/30">
                                    <div className="space-y-0.5">
                                        <p className="text-sm font-semibold">Activar Bot Automático en CRMInbox</p>
                                        <p className="text-xs text-muted-foreground">
                                            Responde automáticamente cuando entra un mensaje y se pausa solo cuando contesta un asesor.
                                        </p>
                                    </div>
                                    <Switch
                                        checked={setting.is_enabled}
                                        onCheckedChange={(v) => setSetting({ ...setting, is_enabled: v })}
                                    />
                                </div>

                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div className="space-y-1">
                                        <Label className="text-xs">Nombre visible del Bot</Label>
                                        <Input
                                            value={setting.bot_name}
                                            onChange={(e) => setSetting({ ...setting, bot_name: e.target.value })}
                                            className="h-8 text-xs"
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label className="text-xs">Cooldown bienvenida (horas)</Label>
                                        <Input
                                            type="number"
                                            min={1}
                                            value={setting.welcome_cooldown_hours}
                                            onChange={(e) =>
                                                setSetting({ ...setting, welcome_cooldown_hours: Number(e.target.value) || 24 })
                                            }
                                            className="h-8 text-xs"
                                        />
                                    </div>
                                </div>

                                <div className="space-y-1.5">
                                    <div className="flex items-center justify-between">
                                        <Label className="text-xs">Mensaje de Bienvenida</Label>
                                        <span className="text-[10px] text-muted-foreground">
                                            Variables: {'{{nombre}}'}, {'{{empresa}}'}, {'{{horario}}'}, {'{{direccion}}'}
                                        </span>
                                    </div>
                                    <Textarea
                                        value={setting.welcome_message}
                                        onChange={(e) => setSetting({ ...setting, welcome_message: e.target.value })}
                                        rows={3}
                                        className="text-xs"
                                    />
                                </div>

                                {/* Menú interactivo */}
                                <div className="rounded-lg border p-3 space-y-2">
                                    <p className="text-xs font-semibold">Opciones del Menú Interactivo</p>
                                    <div className="space-y-2">
                                        {(setting.menu_options ?? []).map((opt, idx) => (
                                            <div key={idx} className="grid grid-cols-12 gap-2 items-center">
                                                <Input
                                                    value={opt.key}
                                                    onChange={(e) => updateMenuOption(idx, 'key', e.target.value)}
                                                    className="col-span-2 h-8 text-xs text-center font-semibold"
                                                    placeholder="1"
                                                />
                                                <Input
                                                    value={opt.label}
                                                    onChange={(e) => updateMenuOption(idx, 'label', e.target.value)}
                                                    className="col-span-5 h-8 text-xs"
                                                    placeholder="Texto de la opción"
                                                />
                                                <Select
                                                    value={opt.action_type}
                                                    onValueChange={(v) => updateMenuOption(idx, 'action_type', v)}
                                                >
                                                    <SelectTrigger className="col-span-5 h-8 text-xs">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {Object.entries(ACTION_LABELS).map(([k, lbl]) => (
                                                            <SelectItem key={k} value={k} className="text-xs">
                                                                {lbl}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        ))}
                                    </div>
                                </div>

                                {/* Horarios laborales y fuera de horario */}
                                <div className="rounded-lg border p-3 space-y-3">
                                    <div className="flex items-center justify-between">
                                        <div>
                                            <p className="text-xs font-semibold">Respuesta Fuera de Horario</p>
                                            <p className="text-[11px] text-muted-foreground">
                                                Avisa cuando escriben fuera de horario (mantiene activo el tracking de reparaciones 24/7).
                                            </p>
                                        </div>
                                        <Switch
                                            checked={setting.off_hours_enabled}
                                            onCheckedChange={(v) => setSetting({ ...setting, off_hours_enabled: v })}
                                        />
                                    </div>
                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-2 items-center">
                                        <div className="space-y-1">
                                            <Label className="text-[11px]">Inicio</Label>
                                            <Input
                                                type="time"
                                                value={setting.working_hours_start}
                                                onChange={(e) => setSetting({ ...setting, working_hours_start: e.target.value })}
                                                className="h-8 text-xs"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label className="text-[11px]">Fin</Label>
                                            <Input
                                                type="time"
                                                value={setting.working_hours_end}
                                                onChange={(e) => setSetting({ ...setting, working_hours_end: e.target.value })}
                                                className="h-8 text-xs"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label className="text-[11px]">Días activos</Label>
                                            <div className="flex gap-1">
                                                {WEEK_DAYS.map((d) => {
                                                    const active = setting.working_days.includes(d.day);
                                                    return (
                                                        <button
                                                            key={d.day}
                                                            type="button"
                                                            onClick={() => toggleWorkingDay(d.day)}
                                                            className={cn(
                                                                'h-8 w-7 rounded border text-[11px] font-semibold',
                                                                active
                                                                    ? 'bg-primary text-primary-foreground border-primary'
                                                                    : 'bg-background text-muted-foreground',
                                                            )}
                                                        >
                                                            {d.label}
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    </div>
                                    <Textarea
                                        value={setting.off_hours_message}
                                        onChange={(e) => setSetting({ ...setting, off_hours_message: e.target.value })}
                                        rows={2}
                                        className="text-xs"
                                        placeholder="Mensaje fuera de horario..."
                                    />
                                </div>

                                {/* Handoff + Anti-Spam */}
                                <div className="rounded-lg border p-3 space-y-3">
                                    <div className="flex items-center gap-1.5 text-xs font-semibold">
                                        <Shield className="size-3.5 text-emerald-500" />
                                        Traspaso a Humano & Escudo Anti-Bucle
                                    </div>
                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                        <div className="space-y-1">
                                            <Label className="text-[11px]">Pausa al responder humano (min)</Label>
                                            <Input
                                                type="number"
                                                min={5}
                                                value={setting.human_pause_minutes}
                                                onChange={(e) =>
                                                    setSetting({ ...setting, human_pause_minutes: Number(e.target.value) || 720 })
                                                }
                                                className="h-8 text-xs"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label className="text-[11px]">Máx. respuestas Bot / hora</Label>
                                            <Input
                                                type="number"
                                                min={1}
                                                value={setting.max_bot_replies_per_hour}
                                                onChange={(e) =>
                                                    setSetting({ ...setting, max_bot_replies_per_hour: Number(e.target.value) || 12 })
                                                }
                                                className="h-8 text-xs"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label className="text-[11px]">Cooldown entre respuestas (seg)</Label>
                                            <Input
                                                type="number"
                                                min={0}
                                                value={setting.reply_cooldown_seconds}
                                                onChange={(e) =>
                                                    setSetting({ ...setting, reply_cooldown_seconds: Number(e.target.value) || 3 })
                                                }
                                                className="h-8 text-xs"
                                            />
                                        </div>
                                    </div>
                                    <div className="space-y-1">
                                        <Label className="text-[11px]">Mensaje al escalar con asesor</Label>
                                        <Input
                                            value={setting.handoff_message}
                                            onChange={(e) => setSetting({ ...setting, handoff_message: e.target.value })}
                                            className="h-8 text-xs"
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <div className="flex items-center justify-between">
                                            <Label className="text-[11px]">Mensaje Fallback (cuando no entiende)</Label>
                                            <Switch
                                                checked={setting.fallback_enabled}
                                                onCheckedChange={(v) => setSetting({ ...setting, fallback_enabled: v })}
                                            />
                                        </div>
                                        <Input
                                            value={setting.fallback_message}
                                            onChange={(e) => setSetting({ ...setting, fallback_message: e.target.value })}
                                            className="h-8 text-xs"
                                        />
                                    </div>
                                </div>

                                <div className="flex justify-end">
                                    <Button type="submit" disabled={saving} className="gap-1.5 text-xs">
                                        <Save className="size-3.5" />
                                        {saving ? 'Guardando...' : 'Guardar Configuración'}
                                    </Button>
                                </div>
                            </form>
                        </TabsContent>

                        {/* TAB 2: REGLAS POR PALABRAS CLAVE */}
                        <TabsContent value="rules" className="space-y-4">
                            <form onSubmit={handleCreateRule} className="rounded-lg border p-3 space-y-3">
                                <p className="text-xs font-semibold">Nueva Regla de Respuesta Automática</p>
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                    <div className="space-y-1">
                                        <Label className="text-[11px]">Nombre</Label>
                                        <Input
                                            value={ruleName}
                                            onChange={(e) => setRuleName(e.target.value)}
                                            placeholder="Ej. Garantía de reparaciones"
                                            className="h-8 text-xs"
                                        />
                                    </div>
                                    <div className="space-y-1 sm:col-span-2">
                                        <Label className="text-[11px]">Palabras clave (separadas por coma)</Label>
                                        <Input
                                            value={ruleKeywords}
                                            onChange={(e) => setRuleKeywords(e.target.value)}
                                            placeholder="garantia, reclamo, fallo, cubre"
                                            className="h-8 text-xs"
                                        />
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 sm:grid-cols-4 gap-2">
                                    <div className="space-y-1">
                                        <Label className="text-[11px]">Coincidencia</Label>
                                        <Select value={ruleMatchType} onValueChange={(v) => setRuleMatchType(v as BotMatchType)}>
                                            <SelectTrigger className="h-8 text-xs">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {Object.entries(MATCH_LABELS).map(([k, lbl]) => (
                                                    <SelectItem key={k} value={k} className="text-xs">
                                                        {lbl}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label className="text-[11px]">Acción</Label>
                                        <Select value={ruleActionType} onValueChange={(v) => setRuleActionType(v as BotActionType)}>
                                            <SelectTrigger className="h-8 text-xs">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {Object.entries(ACTION_LABELS).map(([k, lbl]) => (
                                                    <SelectItem key={k} value={k} className="text-xs">
                                                        {lbl}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label className="text-[11px]">Etiqueta automática</Label>
                                        <Select value={ruleTagId} onValueChange={setRuleTagId}>
                                            <SelectTrigger className="h-8 text-xs">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="none">Ninguna</SelectItem>
                                                {tags.map((t) => (
                                                    <SelectItem key={t.id} value={String(t.id)} className="text-xs">
                                                        {t.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label className="text-[11px]">Asignar agente / Prioridad</Label>
                                        <div className="flex gap-1">
                                            <Select value={ruleUserId} onValueChange={setRuleUserId}>
                                                <SelectTrigger className="h-8 text-xs flex-1">
                                                    <SelectValue placeholder="Agente" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="none">Sin asignar</SelectItem>
                                                    {agents.map((a) => (
                                                        <SelectItem key={a.id} value={String(a.id)} className="text-xs">
                                                            {a.name}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            <Input
                                                type="number"
                                                value={rulePriority}
                                                onChange={(e) => setRulePriority(e.target.value)}
                                                className="h-8 w-14 text-xs text-center"
                                                title="Prioridad (menor = primero)"
                                            />
                                        </div>
                                    </div>
                                </div>

                                {(ruleActionType === 'reply' || ruleActionType === 'handoff_human') && (
                                    <Textarea
                                        value={ruleResponse}
                                        onChange={(e) => setRuleResponse(e.target.value)}
                                        rows={2}
                                        placeholder="Texto de respuesta automática..."
                                        className="text-xs"
                                    />
                                )}

                                <Button type="submit" size="sm" className="gap-1.5 text-xs">
                                    <Plus className="size-3.5" />
                                    Agregar Regla
                                </Button>
                            </form>

                            <div className="space-y-2">
                                {rules.length === 0 ? (
                                    <p className="text-center text-xs text-muted-foreground py-4">
                                        No hay reglas personalizadas todavía. El menú y consultas a FixSale funcionan automáticamente.
                                    </p>
                                ) : (
                                    rules.map((r) => (
                                        <div
                                            key={r.id}
                                            className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-2.5 text-xs"
                                        >
                                            <div className="space-y-1 min-w-0 flex-1">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <span className="font-semibold">{r.name}</span>
                                                    <Badge variant="outline" className="text-[10px]">
                                                        {MATCH_LABELS[r.match_type]}
                                                    </Badge>
                                                    <Badge variant="secondary" className="text-[10px]">
                                                        {ACTION_LABELS[r.action_type]}
                                                    </Badge>
                                                    {r.tag && (
                                                        <span
                                                            className="rounded px-1.5 py-0.5 text-[10px] text-white"
                                                            style={{ backgroundColor: r.tag.color }}
                                                        >
                                                            {r.tag.name}
                                                        </span>
                                                    )}
                                                    <span className="text-[10px] text-muted-foreground">
                                                        {r.hits_count} usos · prio {r.priority}
                                                    </span>
                                                </div>
                                                <p className="text-[11px] text-muted-foreground">
                                                    Claves: {r.keywords.join(', ')}
                                                </p>
                                            </div>
                                            <div className="flex items-center gap-2">
                                                <Switch
                                                    checked={r.is_active}
                                                    onCheckedChange={() => handleToggleRule(r)}
                                                />
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    className="h-7 text-destructive"
                                                    onClick={() => handleDeleteRule(r.id)}
                                                >
                                                    <Trash2 className="size-3.5" />
                                                </Button>
                                            </div>
                                        </div>
                                    ))
                                )}
                            </div>
                        </TabsContent>

                        {/* TAB 3: SIMULADOR EN VIVO */}
                        <TabsContent value="simulator" className="space-y-3">
                            <div className="flex flex-wrap items-center gap-2 rounded-lg border p-2.5 bg-muted/30">
                                <Label className="text-xs shrink-0">Teléfono de prueba (opcional):</Label>
                                <Input
                                    value={simPhone}
                                    onChange={(e) => setSimPhone(e.target.value)}
                                    placeholder="Ej. 584123334455 (para probar órdenes reales)"
                                    className="h-8 text-xs flex-1 min-w-[200px]"
                                />
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="h-8 text-xs"
                                    onClick={() => {
                                        setSimMessages([]);
                                        setSimState(null);
                                    }}
                                >
                                    Limpiar chat
                                </Button>
                            </div>

                            <div className="flex flex-wrap gap-1.5">
                                {['hola', '1', '2', '3', '4', '5'].map((preset) => (
                                    <Button
                                        key={preset}
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        className="h-7 text-xs"
                                        onClick={() => runSimulation(preset)}
                                    >
                                        Probar &ldquo;{preset}&rdquo;
                                    </Button>
                                ))}
                            </div>

                            <div className="h-64 overflow-y-auto rounded-lg border bg-muted/20 p-3 space-y-2">
                                {simMessages.length === 0 ? (
                                    <p className="text-center text-xs text-muted-foreground py-12">
                                        Escribe un mensaje abajo para simular cómo responderá tu Bot (no envía nada por WhatsApp).
                                    </p>
                                ) : (
                                    simMessages.map((m) => (
                                        <div
                                            key={m.id}
                                            className={cn(
                                                'rounded-lg px-3 py-2 text-xs max-w-[85%] whitespace-pre-wrap',
                                                m.from === 'user'
                                                    ? 'ml-auto bg-primary text-primary-foreground'
                                                    : m.from === 'note'
                                                      ? 'mx-auto bg-amber-500/15 text-amber-800 dark:text-amber-300 border border-amber-500/30'
                                                      : 'mr-auto bg-card border',
                                            )}
                                        >
                                            <p>{m.text}</p>
                                            {m.meta && (
                                                <p className="mt-1 text-[10px] opacity-70">{m.meta}</p>
                                            )}
                                        </div>
                                    ))
                                )}
                            </div>

                            <div className="flex gap-2">
                                <Input
                                    value={simInput}
                                    onChange={(e) => setSimInput(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            runSimulation();
                                        }
                                    }}
                                    placeholder="Simula un mensaje del cliente..."
                                    className="h-9 text-xs"
                                />
                                <Button
                                    type="button"
                                    onClick={() => runSimulation()}
                                    disabled={simLoading || !simInput.trim()}
                                    className="gap-1.5 text-xs"
                                >
                                    <Send className="size-3.5" />
                                    Probar
                                </Button>
                            </div>
                        </TabsContent>
                    </Tabs>
                )}
            </DialogContent>
        </Dialog>
    );
}
