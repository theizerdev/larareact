import { CheckCircle2, Copy, Key, Play, Plus, RefreshCw, Trash2, Webhook, XCircle } from 'lucide-react';
import React, { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type {
    CrmApiKeyRecord,
    CrmSucursal,
    CrmWebhookDeliveryRecord,
    CrmWebhookRecord,
} from '../types';

interface IntegrationsModalProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    sucursales: CrmSucursal[];
    availableScopes: string[];
    availableEvents: string[];
    baseUrl: string;
    csrfToken: string;
}

export default function IntegrationsModal({
    open,
    onOpenChange,
    sucursales,
    availableScopes,
    availableEvents,
    baseUrl,
    csrfToken,
}: IntegrationsModalProps) {
    const [apiKeys, setApiKeys] = useState<CrmApiKeyRecord[]>([]);
    const [webhooks, setWebhooks] = useState<CrmWebhookRecord[]>([]);
    const [loading, setLoading] = useState(false);

    // Form API Key
    const [keyName, setKeyName] = useState('');
    const [keySucursalId, setKeySucursalId] = useState<string>('all');
    const [selectedScopes, setSelectedScopes] = useState<string[]>(availableScopes);
    const [plainKeyOnce, setPlainKeyOnce] = useState<string | null>(null);

    // Form Webhook
    const [whName, setWhName] = useState('');
    const [whUrl, setWhUrl] = useState('');
    const [whSucursalId, setWhSucursalId] = useState<string>('all');
    const [selectedEvents, setSelectedEvents] = useState<string[]>(availableEvents);
    const [plainSecretOnce, setPlainSecretOnce] = useState<string | null>(null);

    // Entregas de webhook seleccionado
    const [deliveries, setDeliveries] = useState<CrmWebhookDeliveryRecord[]>([]);
    const [selectedWebhookName, setSelectedWebhookName] = useState<string | null>(null);

    const loadData = useCallback(async () => {
        setLoading(true);

        try {
            const res = await fetch('/admin/crm-inbox/api/integrations', {
                headers: { Accept: 'application/json' },
            });

            if (res.ok) {
                const json = await res.json();
                setApiKeys(json.api_keys ?? []);
                setWebhooks(json.webhooks ?? []);
            }
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        if (!open) {
            return;
        }

        let cancelled = false;

        const run = async () => {
            try {
                const res = await fetch('/admin/crm-inbox/api/integrations', {
                    headers: { Accept: 'application/json' },
                });

                if (res.ok && !cancelled) {
                    const json = await res.json();

                    if (!cancelled) {
                        setApiKeys(json.api_keys ?? []);
                        setWebhooks(json.webhooks ?? []);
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

    const handleOpenChange = (next: boolean) => {
        if (!next) {
            setPlainKeyOnce(null);
            setPlainSecretOnce(null);
        }

        onOpenChange(next);
    };

    const copyText = (text: string) => {
        navigator.clipboard?.writeText(text);
        toast.success('Copiado al portapapeles');
    };

    const handleCreateKey = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!keyName.trim() || selectedScopes.length === 0) {
return;
}

        const res = await fetch('/admin/crm-inbox/api/integrations/api-keys', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({
                name: keyName.trim(),
                sucursal_id: keySucursalId === 'all' ? null : Number(keySucursalId),
                scopes: selectedScopes,
            }),
        });

        const json = await res.json();

        if (res.ok) {
            setPlainKeyOnce(json.plain_key);
            setKeyName('');
            toast.success('API Key generada. Cópiala ahora, no se volverá a mostrar.');
            loadData();
        } else {
            toast.error(json.message || 'No se pudo generar la API Key');
        }
    };

    const handleToggleKey = async (id: number) => {
        const res = await fetch(`/admin/crm-inbox/api/integrations/api-keys/${id}/toggle`, {
            method: 'PATCH',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
        });

        if (res.ok) {
loadData();
}
    };

    const handleDeleteKey = async (id: number) => {
        const res = await fetch(`/admin/crm-inbox/api/integrations/api-keys/${id}`, {
            method: 'DELETE',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
        });

        if (res.ok) {
            toast.success('API Key eliminada');
            loadData();
        }
    };

    const handleCreateWebhook = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!whName.trim() || !whUrl.trim() || selectedEvents.length === 0) {
return;
}

        const res = await fetch('/admin/crm-inbox/api/integrations/webhooks', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({
                name: whName.trim(),
                url: whUrl.trim(),
                sucursal_id: whSucursalId === 'all' ? null : Number(whSucursalId),
                events: selectedEvents,
            }),
        });

        const json = await res.json();

        if (res.ok) {
            setPlainSecretOnce(json.plain_secret);
            setWhName('');
            setWhUrl('');
            toast.success('Webhook registrado correctamente');
            loadData();
        } else {
            toast.error(json.message || 'No se pudo crear el Webhook');
        }
    };

    const handleTestWebhook = async (wh: CrmWebhookRecord) => {
        const res = await fetch(`/admin/crm-inbox/api/integrations/webhooks/${wh.id}/test`, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
        });
        const json = await res.json();

        if (json.ok) {
            toast.success(`Prueba exitosa (HTTP ${json.delivery?.response_status})`);
        } else {
            toast.error(`Fallo prueba (HTTP ${json.delivery?.response_status ?? 'ERR'})`);
        }

        loadDeliveries(wh);
        loadData();
    };

    const loadDeliveries = async (wh: CrmWebhookRecord) => {
        setSelectedWebhookName(wh.name);
        const res = await fetch(`/admin/crm-inbox/api/integrations/webhooks/${wh.id}/deliveries`, {
            headers: { Accept: 'application/json' },
        });

        if (res.ok) {
            const json = await res.json();
            setDeliveries(json.deliveries ?? []);
        }
    };

    const handleDeleteWebhook = async (id: number) => {
        const res = await fetch(`/admin/crm-inbox/api/integrations/webhooks/${id}`, {
            method: 'DELETE',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
        });

        if (res.ok) {
            toast.success('Webhook eliminado');
            loadData();
        }
    };

    const sampleCurl = `curl -X POST "${baseUrl}/api/v1/crm-inbox/messages/send" \\
  -H "X-API-Key: ${plainKeyOnce || 'crmi_TU_API_KEY'}" \\
  -H "Content-Type: application/json" \\
  -d '{"phone":"584121234567","message":"Hola desde sistema externo"}'`;

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-4xl p-6">
                <DialogHeader>
                    <DialogTitle>Integraciones CRMInbox (API REST & Webhooks)</DialogTitle>
                    <DialogDescription>
                        Conecta sistemas externos (WispHub, E-commerce, ERPs, n8n) con API Keys por scope y Webhooks firmados HMAC-SHA256.
                    </DialogDescription>
                </DialogHeader>

                <Tabs defaultValue="api-keys" className="space-y-4">
                    <TabsList className="grid w-full grid-cols-2">
                        <TabsTrigger value="api-keys" className="gap-1.5">
                            <Key className="size-3.5" />
                            API Keys ({apiKeys.length})
                        </TabsTrigger>
                        <TabsTrigger value="webhooks" className="gap-1.5">
                            <Webhook className="size-3.5" />
                            Webhooks Salientes ({webhooks.length})
                        </TabsTrigger>
                    </TabsList>

                    <TabsContent value="api-keys" className="space-y-4">
                        {plainKeyOnce && (
                            <div className="rounded-lg border border-emerald-500/40 bg-emerald-500/10 p-3 space-y-2 text-xs">
                                <p className="font-semibold text-emerald-700 dark:text-emerald-300">
                                    Copia tu nueva API Key (solo se muestra una vez):
                                </p>
                                <div className="flex items-center gap-2">
                                    <code className="flex-1 rounded bg-background px-2 py-1 font-mono text-xs border">
                                        {plainKeyOnce}
                                    </code>
                                    <Button size="sm" variant="outline" onClick={() => copyText(plainKeyOnce)}>
                                        <Copy className="size-3.5" />
                                    </Button>
                                </div>
                            </div>
                        )}

                        <form onSubmit={handleCreateKey} className="space-y-4 rounded-xl border bg-muted/20 p-4">
                            <p className="text-sm font-semibold">Generar nueva API Key</p>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Nombre del proyecto</Label>
                                    <Input
                                        value={keyName}
                                        onChange={(e) => setKeyName(e.target.value)}
                                        placeholder="Ej. WispHub Producción"
                                        className="h-9 text-sm"
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Sucursal (opcional)</Label>
                                    <Select value={keySucursalId} onValueChange={setKeySucursalId}>
                                        <SelectTrigger className="h-9 text-sm">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="all">Todas las sucursales</SelectItem>
                                            {sucursales.map((s) => (
                                                <SelectItem key={s.id} value={String(s.id)}>
                                                    {s.nombre}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>

                            <div className="space-y-1.5">
                                <Label className="text-xs">Scopes permitidos</Label>
                                <div className="flex flex-wrap gap-3">
                                    {availableScopes.map((scope) => (
                                        <label key={scope} className="flex items-center gap-1.5 text-xs cursor-pointer">
                                            <Checkbox
                                                checked={selectedScopes.includes(scope)}
                                                onCheckedChange={(checked) =>
                                                    setSelectedScopes((prev) =>
                                                        checked
                                                            ? [...prev, scope]
                                                            : prev.filter((s) => s !== scope),
                                                    )
                                                }
                                            />
                                            <code>{scope}</code>
                                        </label>
                                    ))}
                                </div>
                            </div>

                            <Button type="submit" size="sm" className="gap-1.5 text-xs">
                                <Plus className="size-3.5" />
                                Crear API Key
                            </Button>
                        </form>

                        <div className="space-y-2">
                            {loading && apiKeys.length === 0 ? (
                                <p className="text-xs text-muted-foreground">Cargando...</p>
                            ) : (
                                apiKeys.map((k) => (
                                    <div
                                        key={k.id}
                                        className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-2.5 text-xs"
                                    >
                                        <div className="space-y-1">
                                            <div className="flex items-center gap-2">
                                                <span className="font-semibold">{k.name}</span>
                                                <code className="rounded bg-muted px-1.5 py-0.5 text-[11px]">
                                                    {k.key_prefix}••••••••
                                                </code>
                                                <Badge variant={k.is_active ? 'default' : 'secondary'}>
                                                    {k.is_active ? 'Activa' : 'Revocada'}
                                                </Badge>
                                            </div>
                                            <div className="flex flex-wrap gap-1">
                                                {k.scopes.map((sc) => (
                                                    <Badge key={sc} variant="outline" className="text-[10px]">
                                                        {sc}
                                                    </Badge>
                                                ))}
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-1.5">
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                className="h-7 text-xs"
                                                onClick={() => handleToggleKey(k.id)}
                                            >
                                                {k.is_active ? 'Revocar' : 'Reactivar'}
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                className="h-7 text-destructive"
                                                onClick={() => handleDeleteKey(k.id)}
                                            >
                                                <Trash2 className="size-3.5" />
                                            </Button>
                                        </div>
                                    </div>
                                ))
                            )}
                        </div>

                        <div className="rounded-lg border bg-muted/40 p-3 space-y-1.5">
                            <div className="flex items-center justify-between">
                                <span className="text-xs font-semibold">Ejemplo cURL de envío</span>
                                <Button size="sm" variant="ghost" className="h-6 text-xs" onClick={() => copyText(sampleCurl)}>
                                    <Copy className="size-3 mr-1" />
                                    Copiar
                                </Button>
                            </div>
                            <pre className="overflow-x-auto text-[11px] font-mono text-muted-foreground">
                                {sampleCurl}
                            </pre>
                        </div>
                    </TabsContent>

                    <TabsContent value="webhooks" className="space-y-4">
                        {plainSecretOnce && (
                            <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 space-y-1.5 text-xs">
                                <p className="font-semibold">
                                    Secret HMAC-SHA256 del Webhook (guárdalo para verificar X-CRMInbox-Signature):
                                </p>
                                <div className="flex items-center gap-2">
                                    <code className="flex-1 rounded bg-background px-2 py-1 font-mono text-xs border">
                                        {plainSecretOnce}
                                    </code>
                                    <Button size="sm" variant="outline" onClick={() => copyText(plainSecretOnce)}>
                                        <Copy className="size-3.5" />
                                    </Button>
                                </div>
                            </div>
                        )}

                        <form onSubmit={handleCreateWebhook} className="space-y-4 rounded-xl border bg-muted/20 p-4">
                            <p className="text-sm font-semibold">Registrar Webhook saliente</p>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Nombre</Label>
                                    <Input
                                        value={whName}
                                        onChange={(e) => setWhName(e.target.value)}
                                        placeholder="Ej. Listener WispHub"
                                        className="h-9 text-sm"
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Sucursal</Label>
                                    <Select value={whSucursalId} onValueChange={setWhSucursalId}>
                                        <SelectTrigger className="h-9 text-sm">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="all">Todas las sucursales</SelectItem>
                                            {sucursales.map((s) => (
                                                <SelectItem key={s.id} value={String(s.id)}>
                                                    {s.nombre}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>
                            <div className="space-y-1.5">
                                <Label className="text-xs">URL destino (HTTPS)</Label>
                                <Input
                                    type="url"
                                    value={whUrl}
                                    onChange={(e) => setWhUrl(e.target.value)}
                                    placeholder="https://tusistema.com/webhooks/fixsale"
                                    className="h-9 text-sm"
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label className="text-xs">Eventos suscritos</Label>
                                <div className="flex flex-wrap gap-3">
                                    {availableEvents.map((ev) => (
                                        <label key={ev} className="flex items-center gap-1.5 text-xs cursor-pointer">
                                            <Checkbox
                                                checked={selectedEvents.includes(ev)}
                                                onCheckedChange={(checked) =>
                                                    setSelectedEvents((prev) =>
                                                        checked ? [...prev, ev] : prev.filter((item) => item !== ev),
                                                    )
                                                }
                                            />
                                            <code>{ev}</code>
                                        </label>
                                    ))}
                                </div>
                            </div>
                            <Button type="submit" size="sm" className="gap-1.5 text-xs">
                                <Plus className="size-3.5" />
                                Guardar Webhook
                            </Button>
                        </form>

                        <div className="space-y-2">
                            {webhooks.map((wh) => (
                                <div key={wh.id} className="rounded-lg border p-2.5 text-xs space-y-2">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div className="min-w-0 space-y-0.5">
                                            <div className="flex items-center gap-2">
                                                <span className="font-semibold">{wh.name}</span>
                                                <Badge variant={wh.is_active ? 'default' : 'secondary'}>
                                                    {wh.is_active ? 'Activo' : 'Inactivo'}
                                                </Badge>
                                                {wh.failure_count > 0 && (
                                                    <Badge variant="destructive" className="text-[10px]">
                                                        {wh.failure_count} fallos
                                                    </Badge>
                                                )}
                                            </div>
                                            <p className="text-muted-foreground truncate">{wh.url}</p>
                                        </div>
                                        <div className="flex items-center gap-1.5">
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                className="h-7 gap-1 text-xs"
                                                onClick={() => handleTestWebhook(wh)}
                                            >
                                                <Play className="size-3" />
                                                Probar Webhook
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                className="h-7 gap-1 text-xs"
                                                onClick={() => loadDeliveries(wh)}
                                            >
                                                <RefreshCw className="size-3" />
                                                Entregas
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                className="h-7 text-destructive"
                                                onClick={() => handleDeleteWebhook(wh.id)}
                                            >
                                                <Trash2 className="size-3.5" />
                                            </Button>
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap gap-1">
                                        {wh.events.map((ev) => (
                                            <Badge key={ev} variant="outline" className="text-[10px]">
                                                {ev}
                                            </Badge>
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </div>

                        {selectedWebhookName && (
                            <div className="rounded-lg border p-3 space-y-2">
                                <p className="text-xs font-semibold">
                                    Últimas entregas · {selectedWebhookName}
                                </p>
                                {deliveries.length === 0 ? (
                                    <p className="text-xs text-muted-foreground">Sin entregas registradas aún.</p>
                                ) : (
                                    <div className="space-y-1.5 max-h-48 overflow-y-auto">
                                        {deliveries.map((d) => (
                                            <div
                                                key={d.id}
                                                className="flex items-center justify-between gap-2 rounded border px-2.5 py-1.5 text-[11px]"
                                            >
                                                <div className="flex items-center gap-2 min-w-0">
                                                    {d.succeeded ? (
                                                        <CheckCircle2 className="size-3.5 text-emerald-500 shrink-0" />
                                                    ) : (
                                                        <XCircle className="size-3.5 text-destructive shrink-0" />
                                                    )}
                                                    <code className="font-semibold">{d.event}</code>
                                                    <span className="text-muted-foreground truncate">
                                                        HTTP {d.response_status ?? 'ERR'} · intento #{d.attempt}
                                                    </span>
                                                </div>
                                                <span className="text-muted-foreground shrink-0">
                                                    {new Date(d.created_at).toLocaleString()}
                                                </span>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}
                    </TabsContent>
                </Tabs>
            </DialogContent>
        </Dialog>
    );
}
