import { Head, Link } from '@inertiajs/react';
import type { ApexOptions } from 'apexcharts';
import {
    Activity,
    ArrowDownLeft,
    ArrowLeft,
    ArrowUpRight,
    Bot,
    CheckCircle2,
    Clock3,
    MessageCircle,
    MessagesSquare,
    Radio,
    RefreshCw,
    Smartphone,
    TriangleAlert,
    Users,
    Wifi,
    WifiOff,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import Chart from 'react-apexcharts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { getEcho } from '@/lib/echo';
import { cn } from '@/lib/utils';

interface DashboardData {
    metrics: {
        total_conversations: number;
        open_conversations: number;
        pending_conversations: number;
        resolved_conversations: number;
        unread_conversations: number;
        average_first_response_minutes: number | null;
        first_response_sla_rate: number | null;
        average_resolution_minutes: number | null;
        average_waiting_customer_minutes: number | null;
        average_waiting_internal_minutes: number | null;
        reopened_conversations: number;
        bot_handoffs: number;
        bot_replies: number;
        bot_fallbacks: number;
        sla_overdue: number;
        sla_minutes: number;
        agent_resolved: number;
        whatsapp_messages_today: number;
        whatsapp_messages_last_24h: number;
        whatsapp_inbound_last_24h: number;
        whatsapp_outbound_last_24h: number;
        whatsapp_lines_total: number;
        whatsapp_lines_connected: number;
        whatsapp_outbound_status: Record<'sent' | 'delivered' | 'read' | 'failed', number>;
    };
    trend: Array<{ label: string; inbound: number; outbound: number }>;
    agentStats: Array<{ name: string; assigned: number; open: number; resolved: number }>;
    lineStats: Array<{ name: string; phone: string | null; status: string; active: boolean; queue_paused: boolean; last_connected_at: string | null }>;
    pipelineStats: Array<{ stage: string; label: string; total: number }>;
    messageExceptions: Array<{ id: number; conversation_id: number; contact_name: string | null; body: string | null; error: string | null; created_at: string | null }>;
    scheduledMessageExceptions: Array<{ id: number; conversation_id: number; contact_name: string | null; body: string; error: string | null; created_at: string | null }>;
    slaAlerts: Array<{ conversation_id: number; contact_name: string | null; assigned_user: string | null; severity: 'warning' | 'critical'; created_at: string | null }>;
    csat: { total_responses: number; average_rating: number };
    generatedAt: string;
}

interface Props {
    initialData: DashboardData;
    initialPeriod: 7 | 30;
    empresaId: number;
    canAccessWhatsapp: boolean;
}

const numberFormatter = new Intl.NumberFormat('es');

function formatNumber(value: number): string {
    return numberFormatter.format(value);
}

function formatTime(value: string): string {
    return new Intl.DateTimeFormat('es', { hour: '2-digit', minute: '2-digit', second: '2-digit' }).format(new Date(value));
}

export default function Dashboard({ initialData, initialPeriod, empresaId, canAccessWhatsapp }: Props) {
    const [data, setData] = useState(initialData);
    const [period, setPeriod] = useState<7 | 30>(initialPeriod);
    const [isRefreshing, setIsRefreshing] = useState(false);
    const [realtime, setRealtime] = useState<'connected' | 'connecting' | 'fallback'>('connecting');
    const [refreshError, setRefreshError] = useState<string | null>(null);
    const [exceptionAction, setExceptionAction] = useState<string | null>(null);
    const [exceptionError, setExceptionError] = useState<string | null>(null);

    const refresh = useCallback(async (selectedPeriod: 7 | 30, showSpinner = false) => {
        if (showSpinner) setIsRefreshing(true);

        try {
            const response = await fetch(`/admin/crm-inbox/api/dashboard?period=${selectedPeriod}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) {
                throw new Error(`No se pudieron actualizar las métricas (HTTP ${response.status}).`);
            }

            const nextData = (await response.json()) as DashboardData;
            setData(nextData);
            setRefreshError(null);
        } catch (error) {
            setRefreshError(error instanceof Error ? error.message : 'No se pudieron actualizar las métricas.');
        } finally {
            setIsRefreshing(false);
        }
    }, []);

    const retryException = useCallback(async (type: 'message' | 'scheduled', id: number) => {
        const key = `${type}-${id}`;
        setExceptionAction(key);
        setExceptionError(null);
        try {
            const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
            const response = await fetch(
                `/admin/crm-inbox/api/${type === 'message' ? 'messages' : 'scheduled-messages'}/${id}/retry`,
                {
                    method: 'POST',
                    headers: { Accept: 'application/json', ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}) },
                    credentials: 'same-origin',
                },
            );
            const result = await response.json();
            if (!response.ok) {
                throw new Error(result.message || 'No se pudo reintentar el envío.');
            }
            await refresh(period);
        } catch (error) {
            setExceptionError(error instanceof Error ? error.message : 'No se pudo reintentar el envío.');
        } finally {
            setExceptionAction(null);
        }
    }, [period, refresh]);

    useEffect(() => {
        const echo = getEcho();
        if (!echo) {
            setRealtime('fallback');
        } else {
            const connection = (echo.connector as { pusher?: { connection?: { state?: string; bind?: (event: string, callback: (state: { current?: string }) => void) => void; unbind?: (event: string, callback: (state: { current?: string }) => void) => void } } }).pusher?.connection;
            const syncConnection = (state?: string) => {
                setRealtime(state === 'connected' ? 'connected' : state === 'connecting' || state === 'initialized' ? 'connecting' : 'fallback');
            };
            const onStateChange = (state: { current?: string }) => syncConnection(state.current);
            syncConnection(connection?.state);
            connection?.bind?.('state_change', onStateChange);

            const channel = echo.private(`crm-inbox.empresa.${empresaId}`);
            let refreshTimer: number | undefined;
            const scheduleRefresh = () => {
                window.clearTimeout(refreshTimer);
                refreshTimer = window.setTimeout(() => void refresh(period), 500);
            };
            channel.subscribed(() => setRealtime('connected'));
            channel.error(() => setRealtime('fallback'));
            channel.listen('.message.received', scheduleRefresh);
            channel.listen('.message.sent', scheduleRefresh);
            channel.listen('.message.status', scheduleRefresh);
            channel.listen('.conversation.updated', scheduleRefresh);

            const pollingTimer = window.setInterval(() => void refresh(period), 30_000);
            return () => {
                window.clearTimeout(refreshTimer);
                window.clearInterval(pollingTimer);
                connection?.unbind?.('state_change', onStateChange);
                echo.leave(`crm-inbox.empresa.${empresaId}`);
            };
        }

        const pollingTimer = window.setInterval(() => void refresh(period), 30_000);
        return () => window.clearInterval(pollingTimer);
    }, [empresaId, period, refresh]);

    const conversationStatusOptions: ApexOptions = {
        chart: { type: 'donut', fontFamily: 'inherit', toolbar: { show: false } },
        labels: ['Abiertos', 'Pendientes', 'Resueltos'],
        colors: ['#0ea5e9', '#f59e0b', '#10b981'],
        dataLabels: { enabled: false },
        legend: { position: 'bottom' },
        stroke: { width: 0 },
        plotOptions: { pie: { donut: { size: '68%' } } },
        tooltip: { y: { formatter: (value) => formatNumber(value) } },
    };

    const deliveryOptions: ApexOptions = {
        ...conversationStatusOptions,
        labels: ['Enviado', 'Entregado', 'Leído', 'Fallido'],
        colors: ['#94a3b8', '#0ea5e9', '#10b981', '#ef4444'],
    };

    const trendOptions: ApexOptions = {
        chart: { type: 'area', fontFamily: 'inherit', toolbar: { show: false }, zoom: { enabled: false }, animations: { enabled: true } },
        colors: ['#22c55e', '#3b82f6'],
        dataLabels: { enabled: false },
        stroke: { curve: 'smooth', width: 3 },
        fill: { type: 'gradient', gradient: { opacityFrom: 0.3, opacityTo: 0.03 } },
        xaxis: { categories: data.trend.map((item) => item.label), labels: { rotate: -35 } },
        yaxis: { min: 0, forceNiceScale: true, labels: { formatter: (value) => formatNumber(Math.round(value)) } },
        legend: { position: 'top', horizontalAlign: 'right' },
        tooltip: { shared: true, y: { formatter: (value) => `${formatNumber(value)} mensajes` } },
    };

    const agentOptions: ApexOptions = {
        chart: { type: 'bar', fontFamily: 'inherit', toolbar: { show: false } },
        colors: ['#6366f1', '#10b981'],
        plotOptions: { bar: { horizontal: true, borderRadius: 4, barHeight: '60%' } },
        dataLabels: { enabled: false },
        xaxis: { categories: data.agentStats.map((agent) => agent.name), min: 0 },
        legend: { position: 'top' },
        tooltip: { y: { formatter: (value) => `${formatNumber(value)} chats` } },
    };

    const trendSeries = useMemo(() => [
        { name: 'Entrantes', data: data.trend.map((item) => item.inbound) },
        { name: 'Salientes', data: data.trend.map((item) => item.outbound) },
    ], [data.trend]);

    const agentSeries = useMemo(() => [
        { name: 'Asignados abiertos', data: data.agentStats.map((agent) => agent.open) },
        { name: 'Resueltos', data: data.agentStats.map((agent) => agent.resolved) },
    ], [data.agentStats]);

    const metricCards = [
        {
            label: 'Conversaciones abiertas',
            value: data.metrics.open_conversations,
            detail: `${formatNumber(data.metrics.unread_conversations)} mensajes sin leer`,
            icon: MessagesSquare,
            color: 'text-sky-600',
        },
        {
            label: 'Respuesta promedio',
            value: data.metrics.average_first_response_minutes === null ? '—' : `${data.metrics.average_first_response_minutes} min`,
            detail: `SLA de primera respuesta: ${data.metrics.first_response_sla_rate === null ? '—' : `${data.metrics.first_response_sla_rate}%`}`,
            icon: Clock3,
            color: 'text-indigo-600',
        },
        {
            label: 'Incumplimientos SLA',
            value: data.metrics.sla_overdue,
            detail: 'Chats esperando respuesta',
            icon: TriangleAlert,
            color: data.metrics.sla_overdue ? 'text-rose-600' : 'text-emerald-600',
        },
        {
            label: 'Mensajes WhatsApp hoy',
            value: data.metrics.whatsapp_messages_today,
            detail: `${formatNumber(data.metrics.whatsapp_messages_last_24h)} en últimas 24 h`,
            icon: MessageCircle,
            color: 'text-emerald-600',
        },
    ];

    const statusChartSeries = [
        data.metrics.open_conversations,
        data.metrics.pending_conversations,
        data.metrics.resolved_conversations,
    ];
    const deliveryChartSeries = [
        data.metrics.whatsapp_outbound_status.sent,
        data.metrics.whatsapp_outbound_status.delivered,
        data.metrics.whatsapp_outbound_status.read,
        data.metrics.whatsapp_outbound_status.failed,
    ];
    const deliveryTotal = deliveryChartSeries.reduce((sum, value) => sum + value, 0);

    return (
        <>
            <Head title="CRM Inbox - Dashboard de Métricas" />
            <div className="space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <div className="flex items-center gap-2">
                            <h1 className="text-xl font-semibold">Dashboard de Métricas</h1>
                            <Badge variant="outline" className={cn(
                                'gap-1.5',
                                realtime === 'connected' ? 'border-emerald-500/40 text-emerald-700' : 'text-muted-foreground',
                            )}>
                                <span className={cn('size-2 rounded-full', realtime === 'connected' ? 'animate-pulse bg-emerald-500' : 'bg-amber-500')} />
                                {realtime === 'connected' ? 'En vivo' : 'Actualización automática'}
                            </Badge>
                        </div>
                        <p className="mt-1 text-sm text-muted-foreground">
                            WhatsApp, atención del equipo y calidad de servicio · Actualizado {formatTime(data.generatedAt)}
                        </p>
                    </div>
                    <div className="flex items-center gap-2">
                        <div className="flex rounded-lg border p-1">
                            {([7, 30] as const).map((days) => (
                                <Button
                                    key={days}
                                    type="button"
                                    size="sm"
                                    variant={period === days ? 'secondary' : 'ghost'}
                                    onClick={() => setPeriod(days)}
                                    className="h-8"
                                >
                                    {days} días
                                </Button>
                            ))}
                        </div>
                        <Button type="button" size="sm" variant="outline" onClick={() => void refresh(period, true)} disabled={isRefreshing}>
                            <RefreshCw className={cn('mr-2 size-4', isRefreshing && 'animate-spin')} />
                            Actualizar
                        </Button>
                        <Button asChild size="sm" variant="outline">
                            <Link href="/admin/crm-inbox"><ArrowLeft className="mr-2 size-4" />Bandeja</Link>
                        </Button>
                    </div>
                </div>

                {refreshError && (
                    <div role="alert" className="rounded-lg border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-800 dark:text-amber-200">
                        {refreshError} Se muestran los últimos datos disponibles.
                    </div>
                )}

                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    {metricCards.map(({ label, value, detail, icon: Icon, color }) => (
                        <Card key={label}>
                            <CardHeader className="flex flex-row items-start justify-between space-y-0 pb-2">
                                <CardTitle className="text-sm font-medium">{label}</CardTitle>
                                <Icon className={cn('size-4', color)} />
                            </CardHeader>
                            <CardContent>
                                <div className="text-2xl font-bold">{typeof value === 'number' ? formatNumber(value) : value}</div>
                                <p className="mt-1 text-xs text-muted-foreground">{detail}</p>
                            </CardContent>
                        </Card>
                    ))}
                </div>

                <div className="grid gap-4 xl:grid-cols-3">
                    <Card className="xl:col-span-2">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2"><Activity className="size-4 text-primary" />Tráfico de WhatsApp</CardTitle>
                            <CardDescription>Mensajes entrantes y salientes durante los últimos {period} días</CardDescription>
                        </CardHeader>
                        <CardContent className="pl-2">
                            <Chart options={trendOptions} series={trendSeries} type="area" height={310} />
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>Estado de conversaciones</CardTitle>
                            <CardDescription>{formatNumber(data.metrics.total_conversations)} conversaciones</CardDescription>
                        </CardHeader>
                        <CardContent>
                            {data.metrics.total_conversations ? (
                                <Chart options={conversationStatusOptions} series={statusChartSeries} type="donut" height={280} />
                            ) : (
                                <div className="flex h-[280px] items-center justify-center text-sm text-muted-foreground">Aún no hay conversaciones</div>
                            )}
                        </CardContent>
                    </Card>
                </div>

                <div className="grid gap-4 xl:grid-cols-3">
                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2"><Smartphone className="size-4 text-emerald-600" />Líneas WhatsApp</CardTitle>
                            <CardDescription>{data.metrics.whatsapp_lines_connected} de {data.metrics.whatsapp_lines_total} conectadas</CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {data.lineStats.length === 0 ? (
                                <p className="text-sm text-muted-foreground">No hay líneas de WhatsApp configuradas.</p>
                            ) : data.lineStats.map((line) => {
                                const connected = line.status === 'connected' && line.active;
                                const connecting = ['connecting', 'qr_ready'].includes(line.status);
                                const StatusIcon = connected ? Wifi : connecting ? Radio : WifiOff;
                                return (
                                    <div key={line.name} className="flex items-center justify-between gap-3 rounded-lg border px-3 py-2.5">
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-medium">{line.name}</p>
                                            <p className="text-xs text-muted-foreground">{line.phone || 'Sin número vinculado'}</p>
                                            {line.queue_paused && <p className="text-[11px] text-amber-700">Cola pausada</p>}
                                        </div>
                                        <Badge variant="outline" className={cn(
                                            'shrink-0 gap-1.5',
                                            connected ? 'border-emerald-500/40 text-emerald-700' : connecting ? 'border-amber-500/40 text-amber-700' : 'text-muted-foreground',
                                        )}>
                                            <StatusIcon className="size-3" />
                                            {connected ? 'Conectada' : connecting ? 'En proceso' : line.status === 'connected' ? 'Inactiva' : 'Desconectada'}
                                        </Badge>
                                    </div>
                                );
                            })}
                            {canAccessWhatsapp && (
                                <Button asChild size="sm" variant="outline" className="w-full">
                                    <Link href="/admin/integrations/whatsapp">Abrir diagnóstico y líneas</Link>
                                </Button>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>Entrega de mensajes</CardTitle>
                            <CardDescription>Salientes de las últimas 24 horas</CardDescription>
                        </CardHeader>
                        <CardContent>
                            {deliveryTotal ? (
                                <Chart options={deliveryOptions} series={deliveryChartSeries} type="donut" height={230} />
                            ) : (
                                <div className="flex h-[230px] items-center justify-center text-sm text-muted-foreground">Sin mensajes salientes recientes</div>
                            )}
                            <div className="grid grid-cols-2 gap-3 border-t pt-4 text-sm">
                                <div className="flex items-center gap-2 text-muted-foreground"><ArrowDownLeft className="size-4 text-emerald-600" />Entrantes <strong className="ml-auto text-foreground">{formatNumber(data.metrics.whatsapp_inbound_last_24h)}</strong></div>
                                <div className="flex items-center gap-2 text-muted-foreground"><ArrowUpRight className="size-4 text-sky-600" />Salientes <strong className="ml-auto text-foreground">{formatNumber(data.metrics.whatsapp_outbound_last_24h)}</strong></div>
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2"><Bot className="size-4" />Derivaciones y satisfacción</CardTitle>
                            <CardDescription>Traspasos del bot y experiencia del cliente</CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-5">
                            <div className="grid grid-cols-2 gap-3">
                                <div className="rounded-lg bg-muted/50 p-3">
                                    <p className="text-xs text-muted-foreground">Derivados por bot</p>
                                    <p className="mt-1 text-xl font-semibold">{formatNumber(data.metrics.bot_handoffs)}</p>
                                </div>
                                <div className="rounded-lg bg-muted/50 p-3">
                                    <p className="text-xs text-muted-foreground">Respuestas automáticas</p>
                                    <p className="mt-1 text-xl font-semibold">{formatNumber(data.metrics.bot_replies)}</p>
                                </div>
                                <div className="rounded-lg bg-muted/50 p-3">
                                    <p className="text-xs text-muted-foreground">Respuestas de fallback</p>
                                    <p className="mt-1 text-xl font-semibold">{formatNumber(data.metrics.bot_fallbacks)}</p>
                                </div>
                                <div className="grid grid-cols-2 gap-3 text-xs text-muted-foreground">
                                    <span>Resolución promedio <strong className="block text-sm text-foreground">{data.metrics.average_resolution_minutes === null ? '—' : `${formatNumber(data.metrics.average_resolution_minutes)} min`}</strong></span>
                                    <span>Reaperturas <strong className="block text-sm text-foreground">{formatNumber(data.metrics.reopened_conversations)}</strong></span>
                                    <span>Espera del cliente <strong className="block text-sm text-foreground">{data.metrics.average_waiting_customer_minutes === null ? '—' : `${formatNumber(data.metrics.average_waiting_customer_minutes)} min`}</strong></span>
                                    <span>Espera interna <strong className="block text-sm text-foreground">{data.metrics.average_waiting_internal_minutes === null ? '—' : `${formatNumber(data.metrics.average_waiting_internal_minutes)} min`}</strong></span>
                                </div>
                                <div className="rounded-lg bg-muted/50 p-3">
                                    <p className="text-xs text-muted-foreground">Atendidos por agentes</p>
                                    <p className="mt-1 text-xl font-semibold">{formatNumber(data.metrics.agent_resolved)}</p>
                                </div>
                            </div>
                            <div className="flex items-center justify-between border-t pt-4">
                                <div>
                                    <p className="text-sm font-medium">CSAT promedio</p>
                                    <p className="text-xs text-muted-foreground">{formatNumber(data.csat.total_responses)} respuestas recibidas</p>
                                </div>
                                <p className="text-2xl font-bold">{data.csat.total_responses ? `${Number(data.csat.average_rating).toFixed(1)}/5` : '—'}</p>
                            </div>
                            <div className="grid grid-cols-2 gap-3 border-t pt-4 text-sm">
                                <span className="flex items-center gap-2 text-muted-foreground"><CheckCircle2 className="size-4 text-emerald-600" />Resueltos</span>
                                <strong className="text-right">{formatNumber(data.metrics.resolved_conversations)}</strong>
                                <span className="flex items-center gap-2 text-muted-foreground"><Users className="size-4 text-indigo-600" />Pendientes</span>
                                <strong className="text-right">{formatNumber(data.metrics.pending_conversations)}</strong>
                            </div>
                        </CardContent>
                    </Card>
                </div>

                <div className="grid gap-4 xl:grid-cols-3">
                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2"><TriangleAlert className="size-4 text-rose-600" />Incidencias de mensajería</CardTitle>
                            <CardDescription>Mensajes con error que requieren revisión o reintento</CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {exceptionError && <p role="alert" className="rounded-md bg-rose-500/10 px-3 py-2 text-xs text-rose-700">{exceptionError}</p>}
                            {data.messageExceptions.length === 0 && data.scheduledMessageExceptions.length === 0 ? (
                                <p className="py-4 text-center text-sm text-muted-foreground">No hay mensajes fallidos pendientes.</p>
                            ) : (
                                <>
                                    {data.messageExceptions.map((item) => {
                                        const key = `message-${item.id}`;
                                        return (
                                            <div key={key} className="flex items-start gap-3 rounded-lg border px-3 py-2.5">
                                                <div className="min-w-0 flex-1">
                                                    <p className="text-xs font-semibold">{item.contact_name || 'Contacto'} · Mensaje fallido</p>
                                                    <p className="mt-1 line-clamp-2 text-xs text-muted-foreground">{item.error || item.body || 'Error de entrega sin detalle'}</p>
                                                </div>
                                                <Button size="sm" variant="outline" disabled={exceptionAction !== null} onClick={() => void retryException('message', item.id)}>
                                                    <RefreshCw className={cn('mr-1.5 size-3.5', exceptionAction === key && 'animate-spin')} />Reintentar
                                                </Button>
                                            </div>
                                        );
                                    })}
                                    {data.scheduledMessageExceptions.map((item) => {
                                        const key = `scheduled-${item.id}`;
                                        return (
                                            <div key={key} className="flex items-start gap-3 rounded-lg border px-3 py-2.5">
                                                <div className="min-w-0 flex-1">
                                                    <p className="text-xs font-semibold">{item.contact_name || 'Contacto'} · Programado fallido</p>
                                                    <p className="mt-1 line-clamp-2 text-xs text-muted-foreground">{item.error || item.body}</p>
                                                </div>
                                                <Button size="sm" variant="outline" disabled={exceptionAction !== null} onClick={() => void retryException('scheduled', item.id)}>
                                                    <RefreshCw className={cn('mr-1.5 size-3.5', exceptionAction === key && 'animate-spin')} />Reintentar
                                                </Button>
                                            </div>
                                        );
                                    })}
                                </>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2"><Clock3 className="size-4 text-amber-600" />Alertas y escalaciones SLA</CardTitle>
                            <CardDescription>Conversaciones que rebasaron los umbrales de primera respuesta en las últimas 24 horas</CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-2">
                            {data.slaAlerts.length === 0 ? (
                                <p className="py-4 text-center text-sm text-muted-foreground">Sin nuevas escalaciones SLA.</p>
                            ) : data.slaAlerts.map((alert, index) => (
                                <div key={`${alert.conversation_id}-${alert.severity}-${alert.created_at}-${index}`} className="flex items-center justify-between gap-3 rounded-lg border px-3 py-2.5">
                                    <div className="min-w-0">
                                        <p className="truncate text-sm font-medium">{alert.contact_name || `Conversación #${alert.conversation_id}`}</p>
                                        <p className="text-xs text-muted-foreground">Responsable: {alert.assigned_user || 'Sin asignar'}</p>
                                    </div>
                                    <Badge variant="outline" className={alert.severity === 'critical' ? 'border-rose-500/40 text-rose-700' : 'border-amber-500/40 text-amber-700'}>
                                        {alert.severity === 'critical' ? 'Crítico' : 'Advertencia'}
                                    </Badge>
                                </div>
                            ))}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2"><Users className="size-4 text-indigo-600" />Pipeline comercial</CardTitle>
                            <CardDescription>Etapas actuales de los contactos CRM</CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {data.pipelineStats.map((item) => {
                                const total = data.pipelineStats.reduce((sum, stage) => sum + stage.total, 0);
                                const percent = total > 0 ? item.total / total * 100 : 0;
                                return (
                                    <div key={item.stage} className="space-y-1.5">
                                        <div className="flex items-center justify-between text-xs">
                                            <span className="text-muted-foreground">{item.label}</span>
                                            <strong>{formatNumber(item.total)}</strong>
                                        </div>
                                        <div className="h-1.5 overflow-hidden rounded-full bg-muted">
                                            <div className="h-full rounded-full bg-primary" style={{ width: `${percent}%` }} />
                                        </div>
                                    </div>
                                );
                            })}
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2"><Users className="size-4" />Productividad por agente</CardTitle>
                        <CardDescription>Conversaciones abiertas asignadas y resueltas</CardDescription>
                    </CardHeader>
                    <CardContent>
                        {data.agentStats.length ? (
                            <Chart options={agentOptions} series={agentSeries} type="bar" height={Math.max(180, data.agentStats.length * 52)} />
                        ) : (
                            <p className="py-8 text-center text-sm text-muted-foreground">No hay conversaciones asignadas a agentes.</p>
                        )}
                        {data.agentStats.length > 0 && (
                            <div className="mt-4 grid gap-2 border-t pt-4 sm:grid-cols-2 lg:grid-cols-3">
                                {data.agentStats.map((agent) => (
                                    <div key={agent.name} className="flex items-center justify-between rounded-md border px-3 py-2 text-sm">
                                        <span className="truncate font-medium">{agent.name}</span>
                                        <span className="ml-2 shrink-0 text-muted-foreground">{agent.resolved}/{agent.assigned}</span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}
