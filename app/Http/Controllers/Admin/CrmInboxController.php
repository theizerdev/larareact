<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\CrmInbox\CrmApiKey;
use App\Models\CrmInbox\CrmBotRule;
use App\Models\CrmInbox\CrmBotDraft;
use App\Models\CrmInbox\CrmBotSetting;
use App\Models\CrmInbox\CrmContact;
use App\Models\CrmInbox\CrmConversation;
use App\Models\CrmInbox\CrmConversationEvent;
use App\Models\CrmInbox\CrmConversationTask;
use App\Models\CrmInbox\CrmMessage;
use App\Models\CrmInbox\CrmQuickReply;
use App\Models\CrmInbox\CrmScheduledMessage;
use App\Models\CrmInbox\CrmTag;
use App\Models\CrmInbox\CrmWebhook;
use App\Models\Empresa;
use App\Models\OrdenReparacion;
use App\Models\Sale;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Services\CrmInbox\CrmDocumentPdfService;
use App\Services\CrmInbox\CrmConversationLifecycleService;
use App\Services\CrmInbox\CrmFollowupService;
use App\Services\CrmInbox\CrmInboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class CrmInboxController extends Controller
{
    public function __construct(
        private CrmInboxService $crmInbox,
    ) {}

    public function dashboard(Request $request, CrmFollowupService $followupService): Response
    {
        $period = $request->integer('period', 7) === 30 ? 30 : 7;

        return Inertia::render('admin/CrmInbox/Dashboard', [
            'initialData' => $this->getDashboardData($this->resolveEmpresaId($request), $period, $followupService),
            'initialPeriod' => $period,
            'empresaId' => $this->resolveEmpresaId($request),
            'canAccessWhatsapp' => Gate::allows('whatsapp.access'),
        ]);
    }

    public function dashboardMetrics(Request $request, CrmFollowupService $followupService): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['nullable', 'integer', 'in:7,30'],
        ]);

        return response()->json($this->getDashboardData(
            $this->resolveEmpresaId($request),
            (int) ($validated['period'] ?? 7),
            $followupService,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function getDashboardData(int $empresaId, int $period, CrmFollowupService $followupService): array
    {
        $conversationBase = CrmConversation::query()->where('empresa_id', $empresaId);
        $conversationSummary = (clone $conversationBase)
            ->selectRaw(
                'COUNT(*) as total_conversations,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as open_conversations,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as pending_conversations,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as resolved_conversations,
                COALESCE(SUM(CASE WHEN channel = ? AND status != ? THEN unread_count ELSE 0 END), 0) as unread_conversations',
                [
                    CrmConversation::STATUS_OPEN,
                    CrmConversation::STATUS_PENDING,
                    CrmConversation::STATUS_RESOLVED,
                    'whatsapp',
                    CrmConversation::STATUS_RESOLVED,
                ]
            )
            ->first();
        $now = now();
        $slaMinutes = max(2, (int) (CrmBotSetting::resolveFor($empresaId)?->sla_critical_minutes ?: 30));
        $slaOverdue = (clone $conversationBase)
            ->where('status', '!=', CrmConversation::STATUS_RESOLVED)
            ->whereNotNull('last_customer_message_at')
            ->where('last_customer_message_at', '<', $now->copy()->subMinutes($slaMinutes))
            ->where(function ($query) {
                $query->whereNull('last_agent_reply_at')
                    ->orWhereColumn('last_agent_reply_at', '<', 'last_customer_message_at');
            })
            ->count();

        $startDate = $now->copy()->subDays($period - 1)->startOfDay();
        $driver = DB::connection(config('database.default') === 'sqlite' ? 'sqlite' : 'landlord')->getDriverName();
        $firstResponseExpression = $driver === 'sqlite'
            ? '(julianday(first_agent_response_at) - julianday(first_customer_message_at)) * 1440'
            : 'TIMESTAMPDIFF(SECOND, first_customer_message_at, first_agent_response_at) / 60';
        $firstResponseQuery = (clone $conversationBase)
            ->whereNotNull('first_customer_message_at')
            ->whereNotNull('first_agent_response_at')
            ->whereColumn('first_agent_response_at', '>=', 'first_customer_message_at')
            ->where('first_customer_message_at', '>=', $startDate);
        $averageFirstResponseMinutes = (clone $firstResponseQuery)
            ->selectRaw("AVG({$firstResponseExpression}) as average_minutes")
            ->value('average_minutes');
        $firstResponseCount = (clone $firstResponseQuery)->count();
        $withinSlaCount = (clone $firstResponseQuery)
            ->whereRaw("{$firstResponseExpression} <= ?", [$slaMinutes])
            ->count();
        $firstResponseSlaRate = $firstResponseCount > 0
            ? round($withinSlaCount / $firstResponseCount * 100, 1)
            : null;

        $resolutionExpression = $driver === 'sqlite'
            ? '(julianday(resolved_at) - julianday(created_at)) * 1440'
            : 'TIMESTAMPDIFF(SECOND, created_at, resolved_at) / 60';
        $resolvedQuery = (clone $conversationBase)
            ->whereNotNull('resolved_at')
            ->whereColumn('resolved_at', '>=', 'created_at')
            ->where('resolved_at', '>=', $startDate);
        $averageResolutionMinutes = ($resolvedQuery->count() > 0)
            ? round((float) (clone $resolvedQuery)->selectRaw("AVG({$resolutionExpression}) as average_minutes")->value('average_minutes'), 1)
            : null;
        $botHandoffs = DB::table('crm_conversation_events')
            ->where('empresa_id', $empresaId)
            ->where('event_type', 'bot_handoff')
            ->where('created_at', '>=', $startDate)
            ->where('created_at', '<=', $now)
            ->count();
        $botMessageMetadata = CrmMessage::query()
            ->join('crm_conversations', 'crm_conversations.id', '=', 'crm_messages.conversation_id')
            ->where('crm_conversations.empresa_id', $empresaId)
            ->where('crm_messages.direction', CrmMessage::DIRECTION_OUTBOUND)
            ->where('crm_messages.created_at', '>=', $startDate)
            ->where('crm_messages.created_at', '<=', $now)
            ->whereNotNull('crm_messages.metadata')
            ->get(['crm_messages.metadata']);
        $botReplies = $botMessageMetadata
            ->filter(fn (CrmMessage $message) => (bool) ($message->metadata['is_bot'] ?? false))
            ->count();
        $botFallbacks = $botMessageMetadata
            ->filter(fn (CrmMessage $message) => ($message->metadata['bot_meta']['source'] ?? null) === 'fallback')
            ->count();
        $reopenedConversations = DB::table('crm_conversation_events')
            ->where('empresa_id', $empresaId)
            ->where('event_type', 'reopened')
            ->where('created_at', '>=', $startDate)
            ->where('created_at', '<=', $now)
            ->count();
        $waitingRows = (clone $conversationBase)
            ->where('created_at', '>=', $startDate)
            ->get([
                'workflow_status',
                'workflow_status_entered_at',
                'waiting_customer_minutes',
                'waiting_internal_minutes',
            ]);
        $averageWaitingCustomerMinutes = $waitingRows->isNotEmpty()
            ? round($waitingRows->avg(function (CrmConversation $conversation) use ($now): int {
                $currentWait = $conversation->workflow_status === CrmConversation::WORKFLOW_WAITING_CUSTOMER
                    && $conversation->workflow_status_entered_at
                    ? max(0, $conversation->workflow_status_entered_at->diffInMinutes($now))
                    : 0;

                return (int) $conversation->waiting_customer_minutes + $currentWait;
            }), 1)
            : null;
        $averageWaitingInternalMinutes = $waitingRows->isNotEmpty()
            ? round($waitingRows->avg(function (CrmConversation $conversation) use ($now): int {
                $currentWait = $conversation->workflow_status === CrmConversation::WORKFLOW_WAITING_INTERNAL
                    && $conversation->workflow_status_entered_at
                    ? max(0, $conversation->workflow_status_entered_at->diffInMinutes($now))
                    : 0;

                return (int) $conversation->waiting_internal_minutes + $currentWait;
            }), 1)
            : null;

        $agentRows = (clone $conversationBase)
            ->whereNotNull('assigned_user_id')
            ->selectRaw(
                'assigned_user_id, COUNT(*) as assigned,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as open,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as resolved',
                [CrmConversation::STATUS_OPEN, CrmConversation::STATUS_RESOLVED]
            )
            ->groupBy('assigned_user_id')
            ->get();
        $agentIds = $agentRows->pluck('assigned_user_id');
        $agents = User::query()->whereIn('id', $agentIds)->pluck('name', 'id');
        $agentStats = $agentRows->map(fn ($row) => [
            'name' => $agents->get($row->assigned_user_id, 'Sin nombre'),
            'assigned' => (int) $row->assigned,
            'open' => (int) $row->open,
            'resolved' => (int) $row->resolved,
        ])->all();

        $trendRows = CrmMessage::query()
            ->join('crm_conversations', 'crm_conversations.id', '=', 'crm_messages.conversation_id')
            ->where('crm_conversations.empresa_id', $empresaId)
            ->where('crm_conversations.channel', 'whatsapp')
            ->where('crm_messages.created_at', '>=', $startDate)
            ->selectRaw('DATE(crm_messages.created_at) as message_day, crm_messages.direction, COUNT(*) as total')
            ->groupByRaw('DATE(crm_messages.created_at), crm_messages.direction')
            ->get();

        $trend = collect(range(0, $period - 1))
            ->map(function (int $offset) use ($startDate, $trendRows) {
                $day = $startDate->copy()->addDays($offset);
                $rows = $trendRows->where('message_day', $day->toDateString());

                return [
                    'label' => $day->format('d M'),
                    'inbound' => (int) $rows->where('direction', CrmMessage::DIRECTION_INBOUND)->sum('total'),
                    'outbound' => (int) $rows->where('direction', CrmMessage::DIRECTION_OUTBOUND)->sum('total'),
                ];
            })
            ->values()
            ->all();

        $messageScope = CrmMessage::query()
            ->join('crm_conversations', 'crm_conversations.id', '=', 'crm_messages.conversation_id')
            ->where('crm_conversations.empresa_id', $empresaId)
            ->where('crm_conversations.channel', 'whatsapp');
        $recentMessages = (clone $messageScope)->where('crm_messages.created_at', '>=', $now->copy()->subDay());
        $messageStatus = (clone $recentMessages)
            ->where('crm_messages.direction', CrmMessage::DIRECTION_OUTBOUND)
            ->selectRaw('crm_messages.status, COUNT(*) as total')
            ->groupBy('crm_messages.status')
            ->pluck('total', 'status');
        $todayMessages = (clone $messageScope)
            ->where('crm_messages.created_at', '>=', $now->copy()->startOfDay())
            ->where('crm_messages.created_at', '<', $now->copy()->addDay()->startOfDay());

        $branches = Sucursal::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->get([
                'id',
                'nombre',
                'whatsapp_status',
                'whatsapp_phone',
                'whatsapp_active',
                'whatsapp_queue_paused',
                'whatsapp_last_connected',
            ]);
        $lineStats = $branches->map(fn (Sucursal $branch) => [
            'name' => $branch->nombre,
            'phone' => $branch->whatsapp_phone,
            'status' => $branch->whatsapp_status ?: 'disconnected',
            'active' => (bool) $branch->whatsapp_active,
            'queue_paused' => (bool) $branch->whatsapp_queue_paused,
            'last_connected_at' => $branch->whatsapp_last_connected?->toIso8601String(),
        ])->values()->all();
        $connectedLines = $branches
            ->where('whatsapp_status', 'connected')
            ->where('whatsapp_active', true)
            ->count();
        $pipelineCounts = CrmContact::query()
            ->where('empresa_id', $empresaId)
            ->selectRaw('pipeline_stage, COUNT(*) as total')
            ->groupBy('pipeline_stage')
            ->pluck('total', 'pipeline_stage');
        $pipelineStats = collect([
            'lead' => 'Prospecto',
            'qualified' => 'Calificado',
            'proposal' => 'Propuesta',
            'won' => 'Ganado',
            'lost' => 'Perdido',
        ])->map(fn (string $label, string $stage) => [
            'stage' => $stage,
            'label' => $label,
            'total' => (int) $pipelineCounts->get($stage, 0),
        ])->values()->all();

        $failedMessages = CrmMessage::query()
            ->with(['conversation.contact'])
            ->whereHas('conversation', fn ($query) => $query->where('empresa_id', $empresaId))
            ->where('direction', CrmMessage::DIRECTION_OUTBOUND)
            ->where('status', 'failed')
            ->orderByDesc('created_at')
            ->limit(8)
            ->get()
            ->map(fn (CrmMessage $message) => [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'contact_name' => $message->conversation?->contact?->name ?: $message->conversation?->contact?->phone,
                'body' => $message->body,
                'error' => $message->metadata['error'] ?? $message->metadata['failure_reason'] ?? null,
                'created_at' => $message->created_at?->toIso8601String(),
            ])->values()->all();
        $failedScheduledMessages = CrmScheduledMessage::query()
            ->with(['conversation.contact'])
            ->where('empresa_id', $empresaId)
            ->where('status', CrmScheduledMessage::STATUS_FAILED)
            ->orderByDesc('updated_at')
            ->limit(8)
            ->get()
            ->map(fn (CrmScheduledMessage $message) => [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'contact_name' => $message->conversation?->contact?->name ?: $message->conversation?->contact?->phone,
                'body' => $message->body,
                'error' => $message->error_message,
                'created_at' => $message->updated_at?->toIso8601String(),
            ])->values()->all();
        $slaAlerts = CrmConversationEvent::query()
            ->with(['conversation.contact', 'conversation.assignedUser:id,name'])
            ->where('empresa_id', $empresaId)
            ->whereIn('event_type', ['sla_warning', 'sla_critical'])
            ->where('created_at', '>=', $now->copy()->subDay())
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (CrmConversationEvent $event) => [
                'conversation_id' => $event->conversation_id,
                'contact_name' => $event->conversation?->contact?->name ?: $event->conversation?->contact?->phone,
                'assigned_user' => $event->conversation?->assignedUser?->name,
                'severity' => $event->event_type === 'sla_critical' ? 'critical' : 'warning',
                'created_at' => $event->created_at?->toIso8601String(),
            ])->values()->all();

        return [
            'metrics' => [
                'total_conversations' => (int) $conversationSummary->total_conversations,
                'open_conversations' => (int) $conversationSummary->open_conversations,
                'pending_conversations' => (int) $conversationSummary->pending_conversations,
                'resolved_conversations' => (int) $conversationSummary->resolved_conversations,
                'unread_conversations' => (int) $conversationSummary->unread_conversations,
                'average_first_response_minutes' => $averageFirstResponseMinutes !== null ? round((float) $averageFirstResponseMinutes, 1) : null,
                'first_response_sla_rate' => $firstResponseSlaRate,
                'average_resolution_minutes' => $averageResolutionMinutes,
                'average_waiting_customer_minutes' => $averageWaitingCustomerMinutes,
                'average_waiting_internal_minutes' => $averageWaitingInternalMinutes,
                'reopened_conversations' => $reopenedConversations,
                'bot_handoffs' => $botHandoffs,
                'bot_replies' => $botReplies,
                'bot_fallbacks' => $botFallbacks,
                'sla_overdue' => $slaOverdue,
                'sla_minutes' => $slaMinutes,
                'agent_resolved' => $resolvedQuery->count(),
                'whatsapp_messages_today' => (int) $todayMessages->count(),
                'whatsapp_messages_last_24h' => (int) $recentMessages->count(),
                'whatsapp_inbound_last_24h' => (int) (clone $recentMessages)->where('crm_messages.direction', CrmMessage::DIRECTION_INBOUND)->count(),
                'whatsapp_outbound_last_24h' => (int) (clone $recentMessages)->where('crm_messages.direction', CrmMessage::DIRECTION_OUTBOUND)->count(),
                'whatsapp_lines_total' => $branches->count(),
                'whatsapp_lines_connected' => $connectedLines,
                'whatsapp_outbound_status' => [
                    'sent' => (int) $messageStatus->get('sent', 0),
                    'delivered' => (int) $messageStatus->get('delivered', 0),
                    'read' => (int) $messageStatus->get('read', 0),
                    'failed' => (int) $messageStatus->get('failed', 0),
                ],
            ],
            'trend' => $trend,
            'agentStats' => $agentStats,
            'lineStats' => $lineStats,
            'pipelineStats' => $pipelineStats,
            'messageExceptions' => $failedMessages,
            'scheduledMessageExceptions' => $failedScheduledMessages,
            'slaAlerts' => $slaAlerts,
            'csat' => $followupService->getCsatSummary($empresaId),
            'generatedAt' => $now->toIso8601String(),
        ];
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $empresaId = $this->resolveEmpresaId($request);

        $agents = User::query()
            ->where('empresa_id', $empresaId)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'sucursal_id']);
        $availability = DB::table('crm_agent_availability')
            ->where('empresa_id', $empresaId)
            ->get()
            ->keyBy('user_id');
        $activeLoads = CrmConversation::query()
            ->where('empresa_id', $empresaId)
            ->where('workflow_status', '!=', CrmConversation::WORKFLOW_RESOLVED)
            ->whereNotNull('assigned_user_id')
            ->selectRaw('assigned_user_id, COUNT(*) as total')
            ->groupBy('assigned_user_id')
            ->pluck('total', 'assigned_user_id');
        $agents->each(function (User $agent) use ($availability, $activeLoads): void {
            $presence = $availability->get($agent->id);
            $agent->setAttribute('availability', $presence?->availability ?? 'available');
            $agent->setAttribute('max_open_conversations', (int) ($presence?->max_open_conversations ?? 10));
            $agent->setAttribute('open_conversations', (int) $activeLoads->get($agent->id, 0));
        });

        $sucursales = Sucursal::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'direccion', 'latitud', 'longitud', 'whatsapp_instance', 'whatsapp_status', 'whatsapp_phone']);

        $tags = CrmTag::query()
            ->where('empresa_id', $empresaId)
            ->orderBy('name')
            ->get();

        $quickReplies = CrmQuickReply::query()
            ->where('empresa_id', $empresaId)
            ->orderBy('shortcut')
            ->get();

        $initialUnreadCount = (int) CrmConversation::query()
            ->where('empresa_id', $empresaId)
            ->where('status', '!=', CrmConversation::STATUS_RESOLVED)
            ->sum('unread_count');

        $whatsappTemplates = [];
        try {
            if (Schema::hasTable('whatsapp_templates')) {
                $whatsappTemplates = WhatsAppTemplate::withoutGlobalScopes()
                    ->where('empresa_id', $empresaId)
                    ->where('activo', true)
                    ->orderBy('nombre')
                    ->get(['id', 'nombre', 'categoria', 'contenido']);
            }
        } catch (\Throwable) {
            $whatsappTemplates = [];
        }

        $empresa = Empresa::with('pais')->find($empresaId);
        $empresaNombre = $empresa?->nombre_comercial ?: ($empresa?->razon_social ?: config('app.name', 'FixSale'));
        $currencySymbol = $empresa?->pais?->simbolo_moneda ?: '$';

        $botEnabled = false;
        $slaConfig = ['warning_minutes' => 10, 'critical_minutes' => 30];
        try {
            $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
            if (Schema::connection($conn)->hasTable('crm_bot_settings')) {
                $resolvedSetting = CrmBotSetting::resolveFor($empresaId);
                $botEnabled = (bool) $resolvedSetting?->is_enabled;
                if ($resolvedSetting) {
                    $slaConfig = [
                        'warning_minutes' => max(1, (int) ($resolvedSetting->sla_warning_minutes ?: 10)),
                        'critical_minutes' => max(2, (int) ($resolvedSetting->sla_critical_minutes ?: 30)),
                    ];
                }
            }
        } catch (\Throwable) {
            $botEnabled = false;
        }

        return Inertia::render('admin/CrmInbox/Index', [
            'agents' => $agents,
            'sucursales' => $sucursales,
            'tags' => $tags,
            'quickReplies' => $quickReplies,
            'whatsappTemplates' => $whatsappTemplates,
            'empresaNombre' => $empresaNombre,
            'currencySymbol' => $currencySymbol,
            'empresaId' => $empresaId,
            'botEnabled' => $botEnabled,
            'slaConfig' => $slaConfig,
            'canManageIntegrations' => Gate::allows('crm_inbox.manage'),
            'availableScopes' => CrmApiKey::AVAILABLE_SCOPES,
            'availableEvents' => CrmWebhook::AVAILABLE_EVENTS,
            'baseUrl' => url('/'),
            'initialUnreadCount' => $initialUnreadCount,
            'currentUserId' => $user?->id,
            'currentUserName' => $user?->name,
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();
        $empresaId = $this->resolveEmpresaId($request);
        $tab = (string) $request->input('tab', 'all');
        $search = trim((string) $request->input('search', ''));
        $tagId = $request->input('tag_id');
        $sucursalId = $request->input('sucursal_id');
        $page = max(1, $request->integer('page', 1));

        $baseQuery = CrmConversation::query()->where('empresa_id', $empresaId);

        $slaSetting = CrmBotSetting::resolveFor($empresaId);
        $warningMinutes = max(1, (int) ($slaSetting?->sla_warning_minutes ?: 10));
        $criticalMinutes = max($warningMinutes + 1, (int) ($slaSetting?->sla_critical_minutes ?: 30));
        $active = fn () => (clone $baseQuery)->where('workflow_status', '!=', CrmConversation::WORKFLOW_RESOLVED);
        $waiting = fn () => (clone $baseQuery)->whereIn('workflow_status', [
            CrmConversation::WORKFLOW_WAITING_CUSTOMER,
            CrmConversation::WORKFLOW_WAITING_INTERNAL,
        ]);
        $needsReply = fn () => (clone $baseQuery)
            ->whereIn('workflow_status', [
                CrmConversation::WORKFLOW_NEW,
                CrmConversation::WORKFLOW_IN_PROGRESS,
            ])
            ->whereNotNull('last_customer_message_at')
            ->where(function ($query) {
                $query->whereNull('last_agent_reply_at')
                    ->orWhereColumn('last_agent_reply_at', '<', 'last_customer_message_at');
            });
        $now = now();
        $counts = [
            'all' => $active()->count(),
            'mine' => (clone $active())->where('assigned_user_id', $user?->id)->count(),
            'unassigned' => (clone $active())->whereNull('assigned_user_id')->count(),
            'resolved' => (clone $baseQuery)->where('workflow_status', CrmConversation::WORKFLOW_RESOLVED)->count(),
            'unread_total' => (int) (clone $active())->sum('unread_count'),
            'new' => (clone $baseQuery)->where('workflow_status', CrmConversation::WORKFLOW_NEW)->count(),
            'waiting' => $waiting()->count(),
            'due_soon' => (clone $needsReply())
                ->where('last_customer_message_at', '>=', $now->copy()->subMinutes($criticalMinutes))
                ->where('last_customer_message_at', '<=', $now->copy()->subMinutes($criticalMinutes - $warningMinutes))
                ->count(),
        ];

        $query = CrmConversation::query()
            ->with(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre'])
            ->where('empresa_id', $empresaId);

        if ($tab === 'mine') {
            $query->where('assigned_user_id', $user?->id)
                ->where('workflow_status', '!=', CrmConversation::WORKFLOW_RESOLVED);
        } elseif ($tab === 'unassigned') {
            $query->whereNull('assigned_user_id')
                ->where('workflow_status', '!=', CrmConversation::WORKFLOW_RESOLVED);
        } elseif ($tab === 'resolved') {
            $query->where('workflow_status', CrmConversation::WORKFLOW_RESOLVED);
        } elseif ($tab === 'new') {
            $query->where('workflow_status', CrmConversation::WORKFLOW_NEW);
        } elseif ($tab === 'waiting') {
            $query->whereIn('workflow_status', [
                CrmConversation::WORKFLOW_WAITING_CUSTOMER,
                CrmConversation::WORKFLOW_WAITING_INTERNAL,
            ]);
        } elseif ($tab === 'due_soon') {
            $query->whereIn('workflow_status', [
                    CrmConversation::WORKFLOW_NEW,
                    CrmConversation::WORKFLOW_IN_PROGRESS,
                ])
                ->whereNotNull('last_customer_message_at')
                ->where('last_customer_message_at', '>=', $now->copy()->subMinutes($criticalMinutes))
                ->where('last_customer_message_at', '<=', $now->copy()->subMinutes($criticalMinutes - $warningMinutes))
                ->where(function ($subQuery) {
                    $subQuery->whereNull('last_agent_reply_at')
                        ->orWhereColumn('last_agent_reply_at', '<', 'last_customer_message_at');
                });
        } else {
            $query->where('workflow_status', '!=', CrmConversation::WORKFLOW_RESOLVED);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('last_message_preview', 'like', "%{$search}%")
                    ->orWhereHas('messages', fn ($messageQuery) => $messageQuery->where('body', 'like', "%{$search}%"))
                    ->orWhereHas('contact', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        if (! empty($tagId)) {
            $query->whereHas('tags', fn ($q) => $q->where('crm_tags.id', (int) $tagId));
        }

        if (! empty($sucursalId)) {
            $query->where('sucursal_id', (int) $sucursalId);
        }

        if ($request->filled('updated_since') && $search === '') {
            $query->where('updated_at', '>=', $request->date('updated_since'));
        }

        $total = (clone $query)->count();
        $conversations = $query
            ->when($tab === 'due_soon', fn ($listQuery) => $listQuery->orderBy('last_customer_message_at'))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(100)
            ->offset(($page - 1) * 100)
            ->get();

        $agentLoads = CrmConversation::query()
            ->where('empresa_id', $empresaId)
            ->where('workflow_status', '!=', CrmConversation::WORKFLOW_RESOLVED)
            ->whereNotNull('assigned_user_id')
            ->selectRaw('assigned_user_id, COUNT(*) as total')
            ->groupBy('assigned_user_id')
            ->pluck('total', 'assigned_user_id');

        return response()->json([
            'conversations' => $conversations,
            'page' => $page,
            'has_more' => $total > $page * 100,
            'total' => $total,
            'counts' => $counts,
            'agent_loads' => $agentLoads,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function showConversation(Request $request, CrmConversation $conversation): JsonResponse
    {
        $this->authorizeEmpresa($request, $conversation->empresa_id);

        return response()->json([
            'conversation' => $conversation->fresh([
                'contact',
                'tags:id,name,color',
                'assignedUser:id,name',
                'sucursal:id,nombre',
            ]),
        ]);
    }

    public function conversationTasks(Request $request, CrmConversation $conversation): JsonResponse
    {
        $this->authorizeEmpresa($request, $conversation->empresa_id);

        return response()->json([
            'tasks' => CrmConversationTask::query()
                ->with('assignedUser:id,name')
                ->where('conversation_id', $conversation->id)
                ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
                ->orderBy('due_at')
                ->orderByDesc('created_at')
                ->get(),
        ]);
    }

    public function storeConversationTask(Request $request, CrmConversation $conversation): JsonResponse
    {
        $this->authorizeEmpresa($request, $conversation->empresa_id);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'assigned_user_id' => ['nullable', 'integer'],
            'due_at' => ['nullable', 'date'],
        ]);

        $this->assertTaskAssigneeBelongsToEmpresa($validated['assigned_user_id'] ?? null, $conversation->empresa_id);
        $task = CrmConversationTask::create([
            'empresa_id' => $conversation->empresa_id,
            'conversation_id' => $conversation->id,
            'created_by' => $request->user()?->id,
            'assigned_user_id' => $validated['assigned_user_id'] ?? null,
            'title' => trim($validated['title']),
            'due_at' => $validated['due_at'] ?? null,
            'status' => 'open',
        ]);

        $this->crmInbox->notifyConversationUpdated($conversation);

        return response()->json(['ok' => true, 'task' => $task->load('assignedUser:id,name')], 201);
    }

    public function updateConversationTask(Request $request, CrmConversationTask $task): JsonResponse
    {
        $this->authorizeEmpresa($request, $task->empresa_id);
        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:180'],
            'assigned_user_id' => ['sometimes', 'nullable', 'integer'],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'required', 'in:open,completed'],
        ]);

        if (array_key_exists('assigned_user_id', $validated)) {
            $this->assertTaskAssigneeBelongsToEmpresa($validated['assigned_user_id'], $task->empresa_id);
        }

        if (array_key_exists('status', $validated)) {
            $validated['completed_at'] = $validated['status'] === 'completed' ? now() : null;
        }
        $task->update($validated);
        $this->crmInbox->notifyConversationUpdated($task->conversation);

        return response()->json(['ok' => true, 'task' => $task->fresh('assignedUser:id,name')]);
    }

    private function assertTaskAssigneeBelongsToEmpresa(?int $userId, int $empresaId): void
    {
        if ($userId === null) {
            return;
        }

        if (! User::query()->where('empresa_id', $empresaId)->whereKey($userId)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'assigned_user_id' => 'El responsable seleccionado no pertenece a esta empresa.',
            ]);
        }
    }

    public function updateAgentAvailability(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'availability' => ['required', 'in:available,unavailable'],
        ]);

        $user = $request->user();
        $empresaId = $this->resolveEmpresaId($request);

        DB::table('crm_agent_availability')->updateOrInsert(
            ['user_id' => $user->id],
            [
                'empresa_id' => $empresaId,
                'sucursal_id' => $user->sucursal_id,
                'availability' => $validated['availability'],
                'updated_at' => now(),
            ]
        );
        event(new \App\Events\CrmInbox\CrmAgentAvailabilityUpdated(
            (int) $user->id,
            $empresaId,
            $validated['availability'],
        ));

        return response()->json([
            'ok' => true,
            'availability' => $validated['availability'],
        ]);
    }

    public function messages(Request $request, CrmConversation $conversation): JsonResponse
    {
        $this->authorizeEmpresa($request, $conversation->empresa_id);

        $afterId = $request->integer('after_id', 0);
        $isPoll = $request->boolean('poll', false);

        if (! $isPoll && $conversation->unread_count > 0) {
            $conversation->update(['unread_count' => 0]);
        }

        $messagesQuery = CrmMessage::query()
            ->with([
                'sender:id,name',
                'replyTo:id,direction,body,message_type,media_filename,sender_user_id',
            ])
            ->where('conversation_id', $conversation->id);

        if ($afterId > 0) {
            $messagesQuery->where('id', '>', $afterId);
        }

        $messages = $messagesQuery
            ->orderBy('id')
            ->limit(250)
            ->get();

        $scheduledMessages = [];
        try {
            $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
            if (Schema::connection($conn)->hasTable('crm_scheduled_messages')) {
                $scheduledMessages = CrmScheduledMessage::query()
                    ->with(['sender:id,name', 'replyTo:id,direction,body,message_type,media_filename'])
                    ->where('conversation_id', $conversation->id)
                    ->whereIn('status', [
                        CrmScheduledMessage::STATUS_PENDING,
                        CrmScheduledMessage::STATUS_PROCESSING,
                        CrmScheduledMessage::STATUS_FAILED,
                    ])
                    ->orderBy('scheduled_for')
                    ->get();
            }
        } catch (\Throwable) {
            $scheduledMessages = [];
        }

        return response()->json([
            'conversation' => $conversation->fresh(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre']),
            'messages' => $messages,
            'scheduled_messages' => $scheduledMessages,
        ]);
    }

    public function sendMessage(Request $request, CrmConversation $conversation): JsonResponse
    {
        $this->authorizeEmpresa($request, $conversation->empresa_id);

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:4096'],
            'is_internal_note' => ['nullable', 'boolean'],
            'is_ptt' => ['nullable', 'boolean'],
            'audio_duration' => ['nullable', 'integer', 'min:0', 'max:600'],
            'reply_to_message_id' => ['nullable', 'integer'],
            'file' => ['nullable', 'file', 'max:16384', 'mimes:jpg,jpeg,png,webp,gif,pdf,ogg,mp3,wav,m4a,webm,doc,docx,xls,xlsx'],
        ]);

        $body = trim((string) ($validated['body'] ?? ''));
        $file = $request->file('file');

        if ($body === '' && ! $file) {
            return response()->json(['message' => 'Escribe un mensaje o adjunta un archivo.'], 422);
        }

        $message = $this->crmInbox->sendMessage(
            $conversation,
            $body,
            $request->user()?->id,
            [
                'is_internal_note' => (bool) ($validated['is_internal_note'] ?? false),
                'is_ptt' => (bool) ($validated['is_ptt'] ?? false),
                'audio_duration' => (int) ($validated['audio_duration'] ?? 0),
                'reply_to_message_id' => ! empty($validated['reply_to_message_id']) ? (int) $validated['reply_to_message_id'] : null,
                'uploaded_file' => $file,
            ]
        );

        return response()->json([
            'ok' => true,
            'message' => $message,
            'conversation' => $conversation->fresh(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre']),
        ], 201);
    }

    public function storeScheduledMessage(Request $request, CrmConversation $conversation): JsonResponse
    {
        $this->authorizeEmpresa($request, $conversation->empresa_id);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:4096'],
            'scheduled_for' => ['required', 'date', 'after:now'],
            'reply_to_message_id' => ['nullable', 'integer'],
        ]);

        $replyToId = null;
        if (! empty($validated['reply_to_message_id'])) {
            $replyTo = CrmMessage::query()
                ->where('conversation_id', $conversation->id)
                ->find((int) $validated['reply_to_message_id']);
            $replyToId = $replyTo?->id;
        }

        $scheduled = CrmScheduledMessage::create([
            'empresa_id' => $conversation->empresa_id,
            'sucursal_id' => $conversation->sucursal_id,
            'conversation_id' => $conversation->id,
            'sender_user_id' => $request->user()?->id,
            'reply_to_message_id' => $replyToId,
            'body' => trim((string) $validated['body']),
            'scheduled_for' => $validated['scheduled_for'],
            'status' => CrmScheduledMessage::STATUS_PENDING,
        ]);

        return response()->json([
            'ok' => true,
            'scheduled_message' => $scheduled->load(['sender:id,name', 'replyTo:id,direction,body,message_type,media_filename']),
        ], 201);
    }

    public function cancelScheduledMessage(Request $request, CrmScheduledMessage $scheduledMessage): JsonResponse
    {
        $this->authorizeEmpresa($request, $scheduledMessage->empresa_id);

        if ($scheduledMessage->status !== CrmScheduledMessage::STATUS_PENDING) {
            return response()->json(['message' => 'Solo se pueden cancelar mensajes pendientes.'], 422);
        }

        $scheduledMessage->update(['status' => CrmScheduledMessage::STATUS_CANCELLED]);

        return response()->json(['ok' => true]);
    }

    public function retryScheduledMessage(Request $request, CrmScheduledMessage $scheduledMessage): JsonResponse
    {
        $this->authorizeEmpresa($request, $scheduledMessage->empresa_id);

        if ($scheduledMessage->status !== CrmScheduledMessage::STATUS_FAILED) {
            return response()->json(['message' => 'Solo se pueden reintentar mensajes fallidos.'], 422);
        }

        $updated = CrmScheduledMessage::query()
            ->whereKey($scheduledMessage->id)
            ->where('status', CrmScheduledMessage::STATUS_FAILED)
            ->update([
                'status' => CrmScheduledMessage::STATUS_PENDING,
                'scheduled_for' => now(),
                'error_message' => null,
            ]);

        if ($updated !== 1) {
            return response()->json(['message' => 'El mensaje cambió de estado. Actualiza la conversación e inténtalo de nuevo.'], 409);
        }

        return response()->json(['ok' => true]);
    }

    public function sendDocument(
        Request $request,
        CrmConversation $conversation,
        CrmDocumentPdfService $pdfService,
    ): JsonResponse {
        $this->authorizeEmpresa($request, $conversation->empresa_id);

        $validated = $request->validate([
            'type' => ['required', 'in:repair_order,sale'],
            'record_id' => ['required', 'integer', 'min:1'],
            'caption' => ['nullable', 'string', 'max:1000'],
        ]);

        $type = (string) $validated['type'];
        $recordId = (int) $validated['record_id'];

        if ($type === 'repair_order') {
            $orden = OrdenReparacion::withoutGlobalScopes()
                ->where('empresa_id', $conversation->empresa_id)
                ->find($recordId);

            if (! $orden) {
                return response()->json(['message' => 'Orden de reparación no encontrada.'], 404);
            }

            $generated = $pdfService->generateRepairOrderPdf($orden);
        } else {
            $sale = Sale::withoutGlobalScopes()
                ->where('empresa_id', $conversation->empresa_id)
                ->find($recordId);

            if (! $sale) {
                return response()->json(['message' => 'Venta POS no encontrada.'], 404);
            }

            $generated = $pdfService->generateSaleReceiptPdf($sale);
        }

        $caption = ! empty($validated['caption']) ? trim((string) $validated['caption']) : $generated['caption'];

        $message = $this->crmInbox->sendMessage(
            $conversation,
            $caption,
            $request->user()?->id,
            [
                'stored_media_path' => $generated['path'],
                'media_filename' => $generated['filename'],
                'media_mime' => 'application/pdf',
                'media_type' => 'document',
                'document_source' => [
                    'type' => $type,
                    'record_id' => $recordId,
                ],
            ]
        );

        return response()->json([
            'ok' => true,
            'message' => $message,
            'conversation' => $conversation->fresh(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre']),
        ], 201);
    }

    public function startConversation(Request $request): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        $validated = $request->validate([
            'phone' => ['required', 'string', 'min:7', 'max:32'],
            'name' => ['nullable', 'string', 'max:255'],
            'sucursal_id' => ['nullable', 'integer'],
            'body' => ['required', 'string', 'max:4096'],
        ]);

        $sucursalId = $validated['sucursal_id'] ?? $request->user()?->sucursal_id;

        $result = $this->crmInbox->startOrSendToPhone(
            $empresaId,
            $sucursalId ? (int) $sucursalId : null,
            (string) $validated['phone'],
            (string) $validated['body'],
            $request->user()?->id,
            ['name' => $validated['name'] ?? null]
        );

        return response()->json([
            'ok' => true,
            'conversation' => $result['conversation'],
            'message' => $result['message'],
        ], 201);
    }

    public function updateConversation(
        Request $request,
        CrmConversation $conversation,
        CrmConversationLifecycleService $lifecycle,
    ): JsonResponse
    {
        $this->authorizeEmpresa($request, $conversation->empresa_id);

        $validated = $request->validate([
            'status' => ['nullable', 'in:open,pending,resolved'],
            'workflow_status' => ['nullable', 'in:' . implode(',', CrmConversation::WORKFLOW_STATUSES)],
            'resolution_reason' => ['nullable', 'string', 'max:1000'],
            'assigned_user_id' => ['nullable', 'integer'],
            'assignment_reason' => ['nullable', 'string', 'max:1000'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer'],
            'mark_read' => ['nullable', 'boolean'],
            'bot_paused' => ['nullable', 'boolean'],
        ]);

        $actor = $request->user();
        $actorName = $actor?->name ?: 'Equipo';
        $oldWorkflowStatus = $conversation->workflow_status ?: CrmConversation::WORKFLOW_NEW;
        $oldAssignedId = $conversation->assigned_user_id;
        $oldBotPaused = (bool) $conversation->bot_paused;
        $oldTags = $conversation->tags()->get(['crm_tags.id', 'crm_tags.name']);

        $targetWorkflowStatus = $validated['workflow_status'] ?? match ($validated['status'] ?? null) {
            CrmConversation::STATUS_RESOLVED => CrmConversation::WORKFLOW_RESOLVED,
            CrmConversation::STATUS_PENDING => CrmConversation::WORKFLOW_WAITING_CUSTOMER,
            CrmConversation::STATUS_OPEN => CrmConversation::WORKFLOW_IN_PROGRESS,
            default => null,
        };
        if ($targetWorkflowStatus === CrmConversation::WORKFLOW_RESOLVED
            && trim((string) ($validated['resolution_reason'] ?? '')) === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'resolution_reason' => 'Indica el motivo de resolución antes de cerrar la conversación.',
            ]);
        }

        $newAssignedId = array_key_exists('assigned_user_id', $validated)
            ? $validated['assigned_user_id']
            : $oldAssignedId;
        $isReassignment = $oldAssignedId !== null
            && $newAssignedId !== null
            && (int) $oldAssignedId !== (int) $newAssignedId;
        if ($isReassignment && trim((string) ($validated['assignment_reason'] ?? '')) === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'assignment_reason' => 'Indica el motivo de la reasignación.',
            ]);
        }
        $targetAgent = null;
        if ($newAssignedId !== null && array_key_exists('assigned_user_id', $validated)) {
            $targetAgent = User::query()
                ->where('empresa_id', $conversation->empresa_id)
                ->find((int) $newAssignedId);
            if (! $targetAgent) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'assigned_user_id' => 'El asesor no pertenece a esta empresa.',
                ]);
            }
            if ((int) $newAssignedId !== (int) $oldAssignedId) {
                $presence = DB::table('crm_agent_availability')->where('user_id', $newAssignedId)->first();
                $load = CrmConversation::query()
                    ->where('empresa_id', $conversation->empresa_id)
                    ->where('assigned_user_id', $newAssignedId)
                    ->where('workflow_status', '!=', CrmConversation::WORKFLOW_RESOLVED)
                    ->where('id', '!=', $conversation->id)
                    ->count();
                if (($presence?->availability ?? 'available') !== 'available') {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'assigned_user_id' => 'El asesor seleccionado está marcado como no disponible.',
                    ]);
                }
                if ($load >= (int) ($presence?->max_open_conversations ?? 10)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'assigned_user_id' => 'El asesor seleccionado alcanzó su capacidad de chats abiertos.',
                    ]);
                }
            }
        }

        if ($targetWorkflowStatus !== null && $targetWorkflowStatus !== $oldWorkflowStatus) {
            $lifecycle->transition(
                $conversation,
                $targetWorkflowStatus,
                $actor?->id,
                $validated['resolution_reason'] ?? null,
                ['source' => 'inbox']
            );
        }

        $updates = [];
        if ($targetWorkflowStatus !== null && $targetWorkflowStatus !== $oldWorkflowStatus) {
            $conversation->refresh();
        }
        if (array_key_exists('assigned_user_id', $validated)) {
            $updates['assigned_user_id'] = $validated['assigned_user_id'];
        }
        if (array_key_exists('bot_paused', $validated)) {
            $updates['bot_paused'] = (bool) $validated['bot_paused'];
            if (! $validated['bot_paused']) {
                $updates['bot_paused_until'] = null;
                $updates['bot_state'] = null;
            }
        }
        if (! empty($validated['mark_read'])) {
            $updates['unread_count'] = 0;
        }
        if ($updates !== []) {
            $conversation->update($updates);
        }

        if ($targetWorkflowStatus !== null && $targetWorkflowStatus !== $oldWorkflowStatus) {
            $statusLabel = match ($targetWorkflowStatus) {
                CrmConversation::WORKFLOW_NEW => 'Nuevo',
                CrmConversation::WORKFLOW_IN_PROGRESS => 'En atención',
                CrmConversation::WORKFLOW_WAITING_CUSTOMER => 'Esperando al cliente',
                CrmConversation::WORKFLOW_WAITING_INTERNAL => 'Esperando internamente',
                default => 'Resuelto',
            };
            $eventText = $targetWorkflowStatus === CrmConversation::WORKFLOW_RESOLVED
                ? "Conversación resuelta por {$actorName}: {$validated['resolution_reason']}"
                : ($oldWorkflowStatus === CrmConversation::WORKFLOW_RESOLVED
                    ? "Conversación reabierta como {$statusLabel} por {$actorName}"
                    : "Estado cambiado a {$statusLabel} por {$actorName}");
            $this->crmInbox->recordSystemEvent($conversation, $eventText, $actor?->id, [
                'event_type' => 'status_changed',
                'from' => $oldWorkflowStatus,
                'to' => $targetWorkflowStatus,
                'resolution_reason' => $validated['resolution_reason'] ?? null,
            ]);
        }

        if (array_key_exists('assigned_user_id', $validated) && (int) ($validated['assigned_user_id'] ?? 0) !== (int) ($oldAssignedId ?? 0)) {
            if ($validated['assigned_user_id']) {
                $agentName = $targetAgent->name;
                $reasonText = $isReassignment ? ' Motivo: ' . trim($validated['assignment_reason']) : '';
                $this->crmInbox->recordSystemEvent($conversation, "Asignado a {$agentName} por {$actorName}.{$reasonText}", $actor?->id, [
                    'event_type' => 'assigned',
                    'assigned_user_id' => (int) $validated['assigned_user_id'],
                    'assignment_reason' => $validated['assignment_reason'] ?? null,
                ]);
            } else {
                $this->crmInbox->recordSystemEvent($conversation, "Conversación liberada (Sin asignar) por {$actorName}", $actor?->id, [
                    'event_type' => 'unassigned',
                ]);
            }
        }

        if (array_key_exists('bot_paused', $validated) && (bool) $validated['bot_paused'] !== $oldBotPaused) {
            $this->crmInbox->recordSystemEvent(
                $conversation,
                $validated['bot_paused'] ? "Bot pausado manualmente por {$actorName}" : "Bot reactivado por {$actorName}",
                $actor?->id,
                ['event_type' => $validated['bot_paused'] ? 'bot_paused' : 'bot_resumed']
            );
        }

        if (array_key_exists('tag_ids', $validated)) {
            $validTags = CrmTag::query()
                ->where('empresa_id', $conversation->empresa_id)
                ->whereIn('id', $validated['tag_ids'])
                ->get(['id', 'name']);
            $validTagIds = $validTags->pluck('id')->all();
            $conversation->tags()->sync($validTagIds);

            $oldIds = $oldTags->pluck('id')->all();
            foreach ($validTags as $t) {
                if (! in_array($t->id, $oldIds, true)) {
                    $this->crmInbox->recordSystemEvent($conversation, "Etiqueta \"{$t->name}\" añadida por {$actorName}", $actor?->id, [
                        'event_type' => 'tag_added',
                        'tag_id' => $t->id,
                    ]);
                }
            }
            foreach ($oldTags as $t) {
                if (! in_array($t->id, $validTagIds, true)) {
                    $this->crmInbox->recordSystemEvent($conversation, "Etiqueta \"{$t->name}\" quitada por {$actorName}", $actor?->id, [
                        'event_type' => 'tag_removed',
                        'tag_id' => $t->id,
                    ]);
                }
            }
        }

        $this->crmInbox->notifyConversationUpdated($conversation);

        return response()->json([
            'ok' => true,
            'conversation' => $conversation->fresh(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre']),
        ]);
    }

    public function bulkUpdateConversations(
        Request $request,
        CrmConversationLifecycleService $lifecycle,
    ): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        $validated = $request->validate([
            'conversation_ids' => ['required', 'array', 'min:1', 'max:100'],
            'conversation_ids.*' => ['integer'],
            'action' => ['required', 'in:assign,status,add_tag,remove_tag'],
            'assigned_user_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:open,pending,resolved'],
            'workflow_status' => ['nullable', 'in:' . implode(',', CrmConversation::WORKFLOW_STATUSES)],
            'resolution_reason' => ['nullable', 'string', 'max:1000'],
            'assignment_reason' => ['nullable', 'string', 'max:1000'],
            'tag_id' => ['nullable', 'integer'],
        ]);

        $actor = $request->user();
        $actorName = $actor?->name ?: 'Equipo';
        $action = (string) $validated['action'];

        $conversations = CrmConversation::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('id', $validated['conversation_ids'])
            ->get();

        if ($conversations->isEmpty()) {
            return response()->json(['message' => 'No se encontraron conversaciones válidas.'], 404);
        }

        $targetAgent = null;
        if ($action === 'assign' && ! empty($validated['assigned_user_id'])) {
            $targetAgent = User::query()
                ->where('empresa_id', $empresaId)
                ->find((int) $validated['assigned_user_id']);
            if (! $targetAgent) {
                return response()->json(['message' => 'Asesor no válido para esta empresa.'], 422);
            }
        }

        if ($action === 'status') {
            $targetStatus = $validated['workflow_status'] ?? match ($validated['status'] ?? null) {
                CrmConversation::STATUS_RESOLVED => CrmConversation::WORKFLOW_RESOLVED,
                CrmConversation::STATUS_PENDING => CrmConversation::WORKFLOW_WAITING_CUSTOMER,
                CrmConversation::STATUS_OPEN => CrmConversation::WORKFLOW_IN_PROGRESS,
                default => null,
            };
            if ($targetStatus === CrmConversation::WORKFLOW_RESOLVED
                && trim((string) ($validated['resolution_reason'] ?? '')) === '') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'resolution_reason' => 'Indica el motivo de resolución.',
                ]);
            }
        } else {
            $targetStatus = null;
        }

        $requiresReassignmentReason = $action === 'assign'
            && $targetAgent
            && $conversations->contains(fn (CrmConversation $conversation) =>
                $conversation->assigned_user_id !== null
                && (int) $conversation->assigned_user_id !== (int) $targetAgent->id
            );
        if ($requiresReassignmentReason && trim((string) ($validated['assignment_reason'] ?? '')) === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'assignment_reason' => 'Indica el motivo de la reasignación.',
            ]);
        }

        $targetTag = null;
        if (in_array($action, ['add_tag', 'remove_tag'], true)) {
            $targetTag = CrmTag::query()
                ->where('empresa_id', $empresaId)
                ->find((int) ($validated['tag_id'] ?? 0));
            if (! $targetTag) {
                return response()->json(['message' => 'Etiqueta no encontrada.'], 422);
            }
        }

        $updatedCount = 0;

        foreach ($conversations as $conversation) {
            if ($action === 'assign') {
                $newAgentId = $targetAgent?->id;
                if ((int) ($conversation->assigned_user_id ?? 0) !== (int) ($newAgentId ?? 0)) {
                    $conversation->update(['assigned_user_id' => $newAgentId]);
                    $msg = $targetAgent
                        ? "Asignado a {$targetAgent->name} por {$actorName} (lote)"
                        : "Conversación liberada (Sin asignar) por {$actorName} (lote)";
                    $this->crmInbox->recordSystemEvent($conversation, $msg, $actor?->id, [
                        'event_type' => 'bulk_assign',
                        'assigned_user_id' => $targetAgent?->id,
                        'assignment_reason' => $validated['assignment_reason'] ?? null,
                    ]);
                    $updatedCount++;
                }
            } elseif ($action === 'status' && $targetStatus !== null) {
                if ($conversation->workflow_status !== $targetStatus) {
                    $previousStatus = $conversation->workflow_status;
                    $lifecycle->transition(
                        $conversation,
                        $targetStatus,
                        $actor?->id,
                        $validated['resolution_reason'] ?? null,
                        ['source' => 'bulk']
                    );
                    $label = $targetStatus === CrmConversation::WORKFLOW_RESOLVED
                        ? "Conversación resuelta: {$validated['resolution_reason']}"
                        : "Estado cambiado a {$targetStatus}";
                    $this->crmInbox->recordSystemEvent($conversation, "{$label} por {$actorName} (lote)", $actor?->id, [
                        'event_type' => 'bulk_status',
                        'from' => $previousStatus,
                        'to' => $targetStatus,
                    ]);
                    $updatedCount++;
                }
            } elseif ($action === 'add_tag' && $targetTag) {
                $alreadyHas = $conversation->tags()->where('crm_tags.id', $targetTag->id)->exists();
                if (! $alreadyHas) {
                    $conversation->tags()->syncWithoutDetaching([$targetTag->id]);
                    $this->crmInbox->recordSystemEvent($conversation, "Etiqueta \"{$targetTag->name}\" añadida por {$actorName} (lote)", $actor?->id, [
                        'event_type' => 'bulk_tag_added',
                    ]);
                    $updatedCount++;
                }
            } elseif ($action === 'remove_tag' && $targetTag) {
                $detached = $conversation->tags()->detach([$targetTag->id]);
                if ($detached > 0) {
                    $this->crmInbox->recordSystemEvent($conversation, "Etiqueta \"{$targetTag->name}\" quitada por {$actorName} (lote)", $actor?->id, [
                        'event_type' => 'bulk_tag_removed',
                    ]);
                    $updatedCount++;
                }
            }

            $this->crmInbox->notifyConversationUpdated($conversation->fresh());
        }

        return response()->json([
            'ok' => true,
            'updated_count' => $updatedCount,
        ]);
    }

    public function reactToMessage(Request $request, CrmMessage $message): JsonResponse
    {
        $message->loadMissing('conversation');
        if (! $message->conversation) {
            return response()->json(['message' => 'Mensaje sin conversación.'], 404);
        }

        $this->authorizeEmpresa($request, $message->conversation->empresa_id);

        if (in_array($message->direction, [CrmMessage::DIRECTION_INTERNAL_NOTE, CrmMessage::DIRECTION_SYSTEM], true)) {
            return response()->json(['message' => 'Solo se puede reaccionar a mensajes de chat.'], 422);
        }

        $validated = $request->validate([
            'emoji' => ['nullable', 'string', 'max:16'],
        ]);

        $result = $this->crmInbox->reactToMessage(
            $message,
            (string) ($validated['emoji'] ?? ''),
            $request->user()
        );

        return response()->json([
            'ok' => true,
            'message' => $result['message'],
        ]);
    }

    public function forwardMessage(Request $request, CrmMessage $message): JsonResponse
    {
        $message->loadMissing('conversation');
        if (! $message->conversation) {
            return response()->json(['message' => 'Mensaje sin conversación.'], 404);
        }

        $empresaId = $message->conversation->empresa_id;
        $this->authorizeEmpresa($request, $empresaId);

        if (in_array($message->direction, [CrmMessage::DIRECTION_INTERNAL_NOTE, CrmMessage::DIRECTION_SYSTEM], true)) {
            return response()->json(['message' => 'No se pueden reenviar notas internas ni eventos del sistema.'], 422);
        }

        $validated = $request->validate([
            'target_conversation_id' => ['nullable', 'integer'],
            'phone' => ['nullable', 'string', 'min:7', 'max:32'],
            'sucursal_id' => ['nullable', 'integer'],
        ]);

        if (! empty($validated['target_conversation_id'])) {
            $targetConversation = CrmConversation::query()
                ->where('empresa_id', $empresaId)
                ->find((int) $validated['target_conversation_id']);

            if (! $targetConversation) {
                return response()->json(['message' => 'Conversación destino no encontrada.'], 404);
            }

            $forwarded = $this->crmInbox->forwardMessage(
                $message,
                $targetConversation,
                $request->user()?->id
            );

            return response()->json([
                'ok' => true,
                'message' => $forwarded,
                'conversation' => $targetConversation->fresh(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre']),
            ], 201);
        }

        if (! empty($validated['phone'])) {
            $sucursalId = $validated['sucursal_id'] ?? $message->conversation->sucursal_id ?? $request->user()?->sucursal_id;
            $sucursal = $sucursalId ? Sucursal::withoutGlobalScopes()->where('empresa_id', $empresaId)->find((int) $sucursalId) : null;
            $empresa = Empresa::find($empresaId);
            $countryCode = $sucursal?->paisTelefono?->codigo_telefonico ?? $empresa?->pais?->codigo_telefonico ?? '+58';
            $formattedPhone = \App\Services\WhatsAppService::formatPhoneNumber((string) $validated['phone'], $countryCode);

            if ($formattedPhone === '') {
                return response()->json(['message' => 'Número telefónico destino inválido.'], 422);
            }

            $contact = CrmContact::firstOrCreate(
                ['empresa_id' => $empresaId, 'phone' => $formattedPhone],
                ['sucursal_id' => $sucursal?->id, 'last_interaction_at' => now()]
            );

            $targetConversation = CrmConversation::query()
                ->where('empresa_id', $empresaId)
                ->where('contact_id', $contact->id)
                ->where('channel', 'whatsapp')
                ->latest('id')
                ->first();

            if (! $targetConversation) {
                $targetConversation = CrmConversation::create([
                    'empresa_id' => $empresaId,
                    'sucursal_id' => $sucursal?->id,
                    'instance_name' => $sucursal?->getWhatsAppInstanceName(),
                    'channel' => 'whatsapp',
                    'contact_id' => $contact->id,
                    'assigned_user_id' => $request->user()?->id,
                    'status' => CrmConversation::STATUS_OPEN,
                    'unread_count' => 0,
                ]);
            }

            $forwarded = $this->crmInbox->forwardMessage(
                $message,
                $targetConversation,
                $request->user()?->id
            );

            return response()->json([
                'ok' => true,
                'message' => $forwarded,
                'conversation' => $targetConversation->fresh(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre']),
            ], 201);
        }

        return response()->json(['message' => 'Elige una conversación destino o escribe un número de teléfono.'], 422);
    }

    public function retryFailedMessage(Request $request, CrmMessage $message): JsonResponse
    {
        $message->loadMissing('conversation');
        $conversation = $message->conversation;
        if (! $conversation) {
            return response()->json(['message' => 'No se encontró la conversación asociada.'], 404);
        }
        $this->authorizeEmpresa($request, $conversation->empresa_id);

        if ($message->direction !== CrmMessage::DIRECTION_OUTBOUND || $message->status !== 'failed') {
            return response()->json(['message' => 'Solo se pueden reintentar mensajes salientes fallidos.'], 422);
        }
        $successfulRetryExists = CrmMessage::query()
            ->where('conversation_id', $conversation->id)
            ->whereJsonContains('metadata->retry_of_message_id', $message->id)
            ->whereNotIn('status', ['failed'])
            ->exists();
        if ($successfulRetryExists) {
            return response()->json(['message' => 'Este mensaje ya fue reenviado correctamente.'], 409);
        }

        $metadata = $message->metadata ?? [];
        $options = [
            'retry_of_message_id' => $message->id,
            'media_type' => $message->message_type,
            'media_filename' => $message->media_filename,
            'media_mime' => $message->media_mime,
        ];
        if ($message->media_path) {
            $options['stored_media_path'] = $message->media_path;
        } elseif (! empty($metadata['media_url_external'])) {
            $options['media_url'] = $metadata['media_url_external'];
        }

        $retriedMessage = $this->crmInbox->sendMessage(
            $conversation,
            (string) ($message->body ?? ''),
            $request->user()?->id,
            $options,
        );

        return response()->json([
            'ok' => $retriedMessage->status !== 'failed',
            'message' => $retriedMessage,
            'conversation' => $conversation->fresh(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre']),
        ], $retriedMessage->status === 'failed' ? 422 : 201);
    }

    public function sendLocation(Request $request, CrmConversation $conversation): JsonResponse
    {
        $this->authorizeEmpresa($request, $conversation->empresa_id);

        $validated = $request->validate([
            'sucursal_id' => ['nullable', 'integer'],
        ]);

        $targetSucursalId = $validated['sucursal_id'] ?? $conversation->sucursal_id ?? $request->user()?->sucursal_id;
        $sucursal = Sucursal::withoutGlobalScopes()
            ->where('empresa_id', $conversation->empresa_id)
            ->when($targetSucursalId, fn ($q) => $q->where('id', (int) $targetSucursalId))
            ->first()
            ?? Sucursal::withoutGlobalScopes()->where('empresa_id', $conversation->empresa_id)->first();

        if (! $sucursal) {
            return response()->json(['message' => 'No se encontró una sucursal asociada para compartir ubicación.'], 404);
        }

        try {
            $message = $this->crmInbox->sendBranchLocation($conversation, $sucursal, $request->user()?->id);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => $message,
            'conversation' => $conversation->fresh(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre']),
        ], 201);
    }

    public function contactContext(Request $request, CrmContact $contact): JsonResponse
    {
        $this->authorizeEmpresa($request, $contact->empresa_id);
        $fixSaleContext = $this->crmInbox->enrichContactContext($contact);
        $fixSaleContext['bot_drafts'] = CrmBotDraft::query()
            ->where('empresa_id', $contact->empresa_id)
            ->where('contact_id', $contact->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get();
        $fixSaleContext['conversation_history'] = CrmConversation::query()
            ->where('empresa_id', $contact->empresa_id)
            ->where('contact_id', $contact->id)
            ->with(['sucursal:id,nombre', 'assignedUser:id,name'])
            ->withCount('messages')
            ->orderByDesc('last_message_at')
            ->limit(20)
            ->get([
                'id',
                'sucursal_id',
                'assigned_user_id',
                'status',
                'workflow_status',
                'last_message_at',
                'last_message_preview',
                'resolution_reason',
            ]);

        return response()->json([
            'contact' => $contact,
            'fixsale_context' => $fixSaleContext,
        ]);
    }

    public function updateBotDraftStatus(Request $request, CrmBotDraft $draft): JsonResponse
    {
        $this->authorizeEmpresa($request, $draft->empresa_id);

        $validated = $request->validate([
            'status' => ['required', 'in:draft,attended,no_show,cancelled'],
        ]);

        $allowedStatuses = match ($draft->status) {
            'draft' => ['attended', 'no_show', 'cancelled'],
            'attended' => ['draft', 'no_show', 'cancelled'],
            'no_show' => ['draft', 'cancelled'],
            default => [],
        };
        if (! in_array($validated['status'], $allowedStatuses, true)) {
            return response()->json(['message' => 'Ese cambio de estado no está permitido para el borrador.'], 409);
        }

        $draft->update([
            'status' => $validated['status'],
            'status_changed_by' => $request->user()?->id,
        ]);

        return response()->json(['ok' => true, 'draft' => $draft->fresh()]);
    }

    public function updateContact(Request $request, CrmContact $contact): JsonResponse
    {
        $this->authorizeEmpresa($request, $contact->empresa_id);

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'external_ref' => ['nullable', 'string', 'max:120'],
            'custom_fields' => ['nullable', 'array'],
            'pipeline_stage' => ['sometimes', 'required', 'in:lead,qualified,proposal,won,lost'],
            'pipeline_lost_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if (($validated['pipeline_stage'] ?? $contact->pipeline_stage) === 'lost'
            && trim((string) ($validated['pipeline_lost_reason'] ?? $contact->pipeline_lost_reason)) === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'pipeline_lost_reason' => 'Indica el motivo de pérdida para cerrar la oportunidad.',
            ]);
        }
        if (array_key_exists('pipeline_stage', $validated)
            && $validated['pipeline_stage'] !== $contact->pipeline_stage) {
            $validated['pipeline_updated_at'] = now();
        }

        $contact->update($validated);

        return response()->json([
            'ok' => true,
            'contact' => $contact->fresh(),
        ]);
    }

    public function promoteContactToClient(Request $request, CrmContact $contact): JsonResponse
    {
        $this->authorizeEmpresa($request, $contact->empresa_id);

        $digits = preg_replace('/\D/', '', (string) $contact->phone) ?: '';
        $lastDigits = strlen($digits) > 10 ? substr($digits, -10) : $digits;

        $cliente = null;
        if (strlen($digits) >= 7) {
            $cliente = Cliente::withoutGlobalScopes()
                ->where('empresa_id', $contact->empresa_id)
                ->where(function ($q) use ($digits, $lastDigits) {
                    $q->where('telefono', 'like', "%{$lastDigits}%")
                        ->orWhere('telefono', 'like', "%{$digits}%");
                })
                ->first();
        }

        if (! $cliente) {
            $cliente = Cliente::create([
                'empresa_id' => $contact->empresa_id,
                'sucursal_id' => $contact->sucursal_id ?? $request->user()?->sucursal_id,
                'nombre' => $contact->name ?: $contact->phone,
                'telefono' => $contact->phone,
                'email' => $contact->email,
                'estado' => true,
            ]);
        }

        return response()->json([
            'ok' => true,
            'cliente' => $cliente,
            'fixsale_context' => $this->crmInbox->enrichContactContext($contact),
        ]);
    }

    public function storeTag(Request $request): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'color' => ['nullable', 'string', 'max:24'],
        ]);

        $tag = CrmTag::firstOrCreate(
            ['empresa_id' => $empresaId, 'name' => trim($validated['name'])],
            ['color' => $validated['color'] ?? '#3b82f6']
        );

        return response()->json(['ok' => true, 'tag' => $tag], 201);
    }

    public function destroyTag(Request $request, CrmTag $tag): JsonResponse
    {
        $this->authorizeEmpresa($request, $tag->empresa_id);
        $tag->delete();

        return response()->json(['ok' => true]);
    }

    public function storeQuickReply(Request $request): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        $validated = $request->validate([
            'shortcut' => ['required', 'string', 'max:60'],
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:2000'],
            'sucursal_id' => ['nullable', 'integer'],
        ]);

        $shortcut = '/' . ltrim(trim($validated['shortcut']), '/');

        $quickReply = CrmQuickReply::updateOrCreate(
            ['empresa_id' => $empresaId, 'shortcut' => $shortcut],
            [
                'sucursal_id' => $validated['sucursal_id'] ?? null,
                'title' => trim($validated['title']),
                'body' => trim($validated['body']),
            ]
        );

        return response()->json(['ok' => true, 'quick_reply' => $quickReply], 201);
    }

    public function updateQuickReply(Request $request, CrmQuickReply $quickReply): JsonResponse
    {
        $this->authorizeEmpresa($request, $quickReply->empresa_id);

        $validated = $request->validate([
            'shortcut' => ['required', 'string', 'max:60'],
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $quickReply->update([
            'shortcut' => '/' . ltrim(trim($validated['shortcut']), '/'),
            'title' => trim($validated['title']),
            'body' => trim($validated['body']),
        ]);

        return response()->json(['ok' => true, 'quick_reply' => $quickReply->fresh()]);
    }

    public function destroyQuickReply(Request $request, CrmQuickReply $quickReply): JsonResponse
    {
        $this->authorizeEmpresa($request, $quickReply->empresa_id);
        $quickReply->delete();

        return response()->json(['ok' => true]);
    }

    public function listIntegrations(Request $request): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        $apiKeys = CrmApiKey::query()
            ->with('sucursal:id,nombre')
            ->where('empresa_id', $empresaId)
            ->orderByDesc('id')
            ->get();

        $webhooks = CrmWebhook::query()
            ->with('sucursal:id,nombre')
            ->withCount('deliveries')
            ->with(['deliveries' => fn ($q) => $q->latest('id')->limit(1)])
            ->where('empresa_id', $empresaId)
            ->orderByDesc('id')
            ->get()
            ->map(function (CrmWebhook $wh) {
                $arr = $wh->toArray();
                $arr['secret_masked'] = substr((string) $wh->secret, 0, 6) . '••••••••';
                return $arr;
            });

        return response()->json([
            'api_keys' => $apiKeys,
            'webhooks' => $webhooks,
        ]);
    }

    public function storeApiKey(Request $request): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'sucursal_id' => ['nullable', 'integer'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', 'in:' . implode(',', CrmApiKey::AVAILABLE_SCOPES)],
        ]);

        $generated = CrmApiKey::generatePlainKey();

        $apiKey = CrmApiKey::create([
            'empresa_id' => $empresaId,
            'sucursal_id' => $validated['sucursal_id'] ?? null,
            'name' => trim($validated['name']),
            'key_prefix' => $generated['prefix'],
            'key_hash' => $generated['hash'],
            'scopes' => array_values(array_unique($validated['scopes'])),
            'is_active' => true,
        ]);

        return response()->json([
            'ok' => true,
            'api_key' => $apiKey->load('sucursal:id,nombre'),
            'plain_key' => $generated['plain'],
        ], 201);
    }

    public function toggleApiKey(Request $request, CrmApiKey $apiKey): JsonResponse
    {
        $this->authorizeEmpresa($request, $apiKey->empresa_id);
        $apiKey->update(['is_active' => ! $apiKey->is_active]);

        return response()->json(['ok' => true, 'api_key' => $apiKey->fresh('sucursal:id,nombre')]);
    }

    public function destroyApiKey(Request $request, CrmApiKey $apiKey): JsonResponse
    {
        $this->authorizeEmpresa($request, $apiKey->empresa_id);
        $apiKey->delete();

        return response()->json(['ok' => true]);
    }

    public function storeWebhook(Request $request): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'url' => ['required', 'url', 'max:500'],
            'sucursal_id' => ['nullable', 'integer'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'in:' . implode(',', CrmWebhook::AVAILABLE_EVENTS)],
            'secret' => ['nullable', 'string', 'min:12', 'max:128'],
        ]);

        $secret = ! empty($validated['secret'])
            ? (string) $validated['secret']
            : ('whsec_' . Str::random(32));

        $webhook = CrmWebhook::create([
            'empresa_id' => $empresaId,
            'sucursal_id' => $validated['sucursal_id'] ?? null,
            'name' => trim($validated['name']),
            'url' => trim($validated['url']),
            'secret' => $secret,
            'events' => array_values(array_unique($validated['events'])),
            'is_active' => true,
        ]);

        return response()->json([
            'ok' => true,
            'webhook' => $webhook->load('sucursal:id,nombre'),
            'plain_secret' => $secret,
        ], 201);
    }

    public function updateWebhook(Request $request, CrmWebhook $webhook): JsonResponse
    {
        $this->authorizeEmpresa($request, $webhook->empresa_id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'url' => ['sometimes', 'url', 'max:500'],
            'events' => ['sometimes', 'array', 'min:1'],
            'events.*' => ['string', 'in:' . implode(',', CrmWebhook::AVAILABLE_EVENTS)],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $webhook->update($validated);

        return response()->json(['ok' => true, 'webhook' => $webhook->fresh('sucursal:id,nombre')]);
    }

    public function destroyWebhook(Request $request, CrmWebhook $webhook): JsonResponse
    {
        $this->authorizeEmpresa($request, $webhook->empresa_id);
        $webhook->delete();

        return response()->json(['ok' => true]);
    }

    public function testWebhook(Request $request, CrmWebhook $webhook): JsonResponse
    {
        $this->authorizeEmpresa($request, $webhook->empresa_id);
        $delivery = $this->crmInbox->sendTestWebhook($webhook);

        return response()->json([
            'ok' => $delivery->succeeded,
            'delivery' => $delivery,
        ]);
    }

    public function webhookDeliveries(Request $request, CrmWebhook $webhook): JsonResponse
    {
        $this->authorizeEmpresa($request, $webhook->empresa_id);

        $deliveries = $webhook->deliveries()
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return response()->json(['deliveries' => $deliveries]);
    }

    public function getBotConfig(Request $request): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);
        $sucursalId = $request->filled('sucursal_id') ? $request->integer('sucursal_id') : null;

        $setting = CrmBotSetting::query()
            ->where('empresa_id', $empresaId)
            ->when($sucursalId !== null, fn ($q) => $q->where('sucursal_id', $sucursalId), fn ($q) => $q->whereNull('sucursal_id'))
            ->first();

        $rules = CrmBotRule::query()
            ->with(['tag:id,name,color', 'assignedUser:id,name'])
            ->where('empresa_id', $empresaId)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        return response()->json([
            'setting' => $setting ? $setting->toArray() : CrmBotSetting::defaultsForEmpresa($empresaId, $sucursalId),
            'rules' => $rules,
        ]);
    }

    public function saveBotConfig(Request $request): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        $validated = $request->validate([
            'sucursal_id' => ['nullable', 'integer'],
            'is_enabled' => ['required', 'boolean'],
            'bot_name' => ['required', 'string', 'max:80'],
            'welcome_message' => ['nullable', 'string', 'max:2000'],
            'welcome_cooldown_hours' => ['required', 'integer', 'min:1', 'max:720'],
            'off_hours_enabled' => ['required', 'boolean'],
            'off_hours_message' => ['nullable', 'string', 'max:2000'],
            'working_hours_start' => ['required', 'string', 'size:5'],
            'working_hours_end' => ['required', 'string', 'size:5'],
            'working_days' => ['nullable', 'array'],
            'working_days.*' => ['integer', 'min:1', 'max:7'],
            'fallback_enabled' => ['required', 'boolean'],
            'fallback_message' => ['nullable', 'string', 'max:2000'],
            'handoff_message' => ['nullable', 'string', 'max:2000'],
            'human_pause_minutes' => ['required', 'integer', 'min:5', 'max:10080'],
            'max_bot_replies_per_hour' => ['required', 'integer', 'min:1', 'max:200'],
            'reply_cooldown_seconds' => ['required', 'integer', 'min:0', 'max:300'],
            'menu_options' => ['nullable', 'array', 'max:10'],
            'menu_options.*.key' => ['required', 'string', 'max:10'],
            'menu_options.*.label' => ['required', 'string', 'max:120'],
            'menu_options.*.action_type' => ['required', 'string', 'in:' . implode(',', CrmBotRule::ACTION_TYPES)],
            'menu_options.*.response_text' => ['nullable', 'string', 'max:2000'],
            'budget_reminder_enabled' => ['nullable', 'boolean'],
            'budget_reminder_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'budget_reminder_message' => ['nullable', 'string', 'max:2000'],
            'pickup_reminder_enabled' => ['nullable', 'boolean'],
            'pickup_reminder_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'pickup_reminder_message' => ['nullable', 'string', 'max:2000'],
            'csat_enabled' => ['nullable', 'boolean'],
            'csat_delay_hours' => ['nullable', 'integer', 'min:1', 'max:336'],
            'csat_message' => ['nullable', 'string', 'max:2000'],
            'auto_assign_enabled' => ['nullable', 'boolean'],
            'auto_assign_agent_ids' => ['nullable', 'array'],
            'auto_assign_agent_ids.*' => ['integer'],
            'sla_warning_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'sla_critical_minutes' => ['nullable', 'integer', 'min:2', 'max:2880'],
        ]);

        $sucursalId = $validated['sucursal_id'] ?? null;

        $setting = CrmBotSetting::updateOrCreate(
            ['empresa_id' => $empresaId, 'sucursal_id' => $sucursalId],
            collect($validated)->except(['sucursal_id'])->all()
        );

        return response()->json([
            'ok' => true,
            'setting' => $setting->fresh(),
        ]);
    }

    public function storeBotRule(Request $request): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        $validated = $request->validate([
            'sucursal_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:120'],
            'keywords' => ['required', 'array', 'min:1'],
            'keywords.*' => ['string', 'max:120'],
            'match_type' => ['required', 'string', 'in:' . implode(',', CrmBotRule::MATCH_TYPES)],
            'action_type' => ['required', 'string', 'in:' . implode(',', CrmBotRule::ACTION_TYPES)],
            'response_text' => ['nullable', 'string', 'max:4000'],
            'assign_tag_id' => ['nullable', 'integer'],
            'assign_user_id' => ['nullable', 'integer'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $rule = CrmBotRule::create([
            'empresa_id' => $empresaId,
            'sucursal_id' => $validated['sucursal_id'] ?? null,
            'name' => trim($validated['name']),
            'keywords' => array_values(array_filter(array_map('trim', $validated['keywords']))),
            'match_type' => $validated['match_type'],
            'action_type' => $validated['action_type'],
            'response_text' => $validated['response_text'] ?? null,
            'assign_tag_id' => $validated['assign_tag_id'] ?? null,
            'assign_user_id' => $validated['assign_user_id'] ?? null,
            'priority' => (int) ($validated['priority'] ?? 10),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return response()->json(['ok' => true, 'rule' => $rule->load(['tag:id,name,color', 'assignedUser:id,name'])], 201);
    }

    public function updateBotRule(Request $request, CrmBotRule $rule): JsonResponse
    {
        $this->authorizeEmpresa($request, $rule->empresa_id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'keywords' => ['sometimes', 'array', 'min:1'],
            'keywords.*' => ['string', 'max:120'],
            'match_type' => ['sometimes', 'string', 'in:' . implode(',', CrmBotRule::MATCH_TYPES)],
            'action_type' => ['sometimes', 'string', 'in:' . implode(',', CrmBotRule::ACTION_TYPES)],
            'response_text' => ['nullable', 'string', 'max:4000'],
            'assign_tag_id' => ['nullable', 'integer'],
            'assign_user_id' => ['nullable', 'integer'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:999'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['keywords'])) {
            $validated['keywords'] = array_values(array_filter(array_map('trim', $validated['keywords'])));
        }

        $rule->update($validated);

        return response()->json(['ok' => true, 'rule' => $rule->fresh(['tag:id,name,color', 'assignedUser:id,name'])]);
    }

    public function destroyBotRule(Request $request, CrmBotRule $rule): JsonResponse
    {
        $this->authorizeEmpresa($request, $rule->empresa_id);
        $rule->delete();

        return response()->json(['ok' => true]);
    }

    public function simulateBot(Request $request): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'sucursal_id' => ['nullable', 'integer'],
            'phone' => ['nullable', 'string', 'max:32'],
            'bot_state' => ['nullable', 'string', 'max:64'],
        ]);

        $result = app(\App\Services\CrmInbox\Bot\CrmBotService::class)->simulate(
            $empresaId,
            $validated['sucursal_id'] ?? null,
            (string) $validated['message'],
            $validated['phone'] ?? null,
            $validated['bot_state'] ?? null,
        );

        return response()->json($result);
    }

    public function getCsatSummary(Request $request, CrmFollowupService $followupService): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);

        return response()->json($followupService->getCsatSummary($empresaId));
    }

    public function runFollowupsNow(Request $request, CrmFollowupService $followupService): JsonResponse
    {
        $empresaId = $this->resolveEmpresaId($request);
        $stats = $followupService->runForEmpresa($empresaId);

        return response()->json([
            'ok' => true,
            'stats' => $stats,
        ]);
    }

    private function resolveEmpresaId(Request $request): int
    {
        return (int) ($request->user()?->empresa_id ?: 1);
    }

    private function authorizeEmpresa(Request $request, int $resourceEmpresaId): void
    {
        $user = $request->user();
        if ($user && $user->isSuperAdmin()) {
            return;
        }

        if ((int) $user?->empresa_id !== $resourceEmpresaId) {
            abort(403, 'No tienes permiso para acceder a este recurso.');
        }
    }
}
