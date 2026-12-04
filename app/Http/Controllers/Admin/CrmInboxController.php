<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\CrmInbox\CrmApiKey;
use App\Models\CrmInbox\CrmBotRule;
use App\Models\CrmInbox\CrmBotSetting;
use App\Models\CrmInbox\CrmContact;
use App\Models\CrmInbox\CrmConversation;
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
use App\Services\CrmInbox\CrmFollowupService;
use App\Services\CrmInbox\CrmInboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class CrmInboxController extends Controller
{
    public function __construct(
        private CrmInboxService $crmInbox,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $empresaId = $this->resolveEmpresaId($request);

        $agents = User::query()
            ->where('empresa_id', $empresaId)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'sucursal_id']);

        $sucursales = Sucursal::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'whatsapp_instance', 'whatsapp_status', 'whatsapp_phone']);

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

        $baseQuery = CrmConversation::query()->where('empresa_id', $empresaId);

        $counts = [
            'all' => (clone $baseQuery)->where('status', '!=', CrmConversation::STATUS_RESOLVED)->count(),
            'mine' => (clone $baseQuery)->where('assigned_user_id', $user?->id)->where('status', '!=', CrmConversation::STATUS_RESOLVED)->count(),
            'unassigned' => (clone $baseQuery)->whereNull('assigned_user_id')->where('status', '!=', CrmConversation::STATUS_RESOLVED)->count(),
            'resolved' => (clone $baseQuery)->where('status', CrmConversation::STATUS_RESOLVED)->count(),
            'unread_total' => (int) (clone $baseQuery)->where('status', '!=', CrmConversation::STATUS_RESOLVED)->sum('unread_count'),
        ];

        $query = CrmConversation::query()
            ->with(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre'])
            ->where('empresa_id', $empresaId);

        if ($tab === 'mine') {
            $query->where('assigned_user_id', $user?->id)
                ->where('status', '!=', CrmConversation::STATUS_RESOLVED);
        } elseif ($tab === 'unassigned') {
            $query->whereNull('assigned_user_id')
                ->where('status', '!=', CrmConversation::STATUS_RESOLVED);
        } elseif ($tab === 'resolved') {
            $query->where('status', CrmConversation::STATUS_RESOLVED);
        } else {
            $query->where('status', '!=', CrmConversation::STATUS_RESOLVED);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('last_message_preview', 'like', "%{$search}%")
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

        $conversations = $query
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json([
            'conversations' => $conversations,
            'counts' => $counts,
            'server_time' => now()->toIso8601String(),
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
                    ->where('status', CrmScheduledMessage::STATUS_PENDING)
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

    public function updateConversation(Request $request, CrmConversation $conversation): JsonResponse
    {
        $this->authorizeEmpresa($request, $conversation->empresa_id);

        $validated = $request->validate([
            'status' => ['nullable', 'in:open,pending,resolved'],
            'assigned_user_id' => ['nullable', 'integer'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer'],
            'mark_read' => ['nullable', 'boolean'],
            'bot_paused' => ['nullable', 'boolean'],
        ]);

        $updates = [];
        if (array_key_exists('status', $validated)) {
            $updates['status'] = $validated['status'];
            if ($validated['status'] === CrmConversation::STATUS_RESOLVED) {
                $updates['bot_paused'] = false;
                $updates['bot_paused_until'] = null;
                $updates['bot_state'] = null;
            }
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

        if (array_key_exists('tag_ids', $validated)) {
            $validTagIds = CrmTag::query()
                ->where('empresa_id', $conversation->empresa_id)
                ->whereIn('id', $validated['tag_ids'])
                ->pluck('id')
                ->all();
            $conversation->tags()->sync($validTagIds);
        }

        $this->crmInbox->notifyConversationUpdated($conversation);

        return response()->json([
            'ok' => true,
            'conversation' => $conversation->fresh(['contact', 'tags:id,name,color', 'assignedUser:id,name', 'sucursal:id,nombre']),
        ]);
    }

    public function contactContext(Request $request, CrmContact $contact): JsonResponse
    {
        $this->authorizeEmpresa($request, $contact->empresa_id);

        return response()->json([
            'contact' => $contact,
            'fixsale_context' => $this->crmInbox->enrichContactContext($contact),
        ]);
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
        ]);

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
