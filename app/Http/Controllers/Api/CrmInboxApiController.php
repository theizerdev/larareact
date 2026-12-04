<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CrmInbox\CrmApiKey;
use App\Models\CrmInbox\CrmContact;
use App\Models\CrmInbox\CrmConversation;
use App\Models\CrmInbox\CrmMessage;
use App\Models\CrmInbox\CrmTag;
use App\Models\Empresa;
use App\Services\CrmInbox\Contracts\ChannelAdapterInterface;
use App\Services\CrmInbox\CrmInboxService;
use App\Services\WhatsAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CrmInboxApiController extends Controller
{
    public function __construct(
        private CrmInboxService $crmInbox,
        private ChannelAdapterInterface $channelAdapter,
    ) {}

    public function health(Request $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $health = $this->channelAdapter->getHealth($apiKey->empresa_id, $apiKey->sucursal_id);

        return response()->json([
            'ok' => true,
            'empresa_id' => $apiKey->empresa_id,
            'sucursal_id' => $apiKey->sucursal_id,
            'api_key_name' => $apiKey->name,
            'scopes' => $apiKey->scopes ?? [],
            'whatsapp' => $health,
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);

        $query = CrmConversation::query()
            ->with(['contact', 'tags:id,name,color', 'assignedUser:id,name'])
            ->where('empresa_id', $apiKey->empresa_id);

        if ($apiKey->sucursal_id !== null) {
            $query->where('sucursal_id', $apiKey->sucursal_id);
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('assigned_user_id')) {
            $query->where('assigned_user_id', (int) $request->input('assigned_user_id'));
        }

        if ($request->filled('phone')) {
            $phoneDigits = preg_replace('/\D/', '', (string) $request->input('phone')) ?: '';
            $query->whereHas('contact', function ($q) use ($phoneDigits) {
                $q->where('phone', 'like', "%{$phoneDigits}%");
            });
        }

        if ($request->filled('tag')) {
            $tag = (string) $request->input('tag');
            $query->whereHas('tags', function ($q) use ($tag) {
                $q->where('name', $tag)->orWhere('id', is_numeric($tag) ? (int) $tag : 0);
            });
        }

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->date('updated_since'));
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 25)));
        $paginator = $query->orderByDesc('last_message_at')->orderByDesc('id')->paginate($perPage);

        return response()->json($paginator);
    }

    public function messages(Request $request, int $id): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $conversation = $this->findConversationForKey($apiKey, $id);

        if (! $conversation) {
            return response()->json(['message' => 'Conversación no encontrada.'], 404);
        }

        $perPage = min(100, max(1, (int) $request->integer('per_page', 50)));
        $messages = CrmMessage::query()
            ->with('sender:id,name')
            ->where('conversation_id', $conversation->id)
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'conversation' => $conversation->load(['contact', 'tags:id,name,color', 'assignedUser:id,name']),
            'messages' => $messages,
        ]);
    }

    public function sendMessage(Request $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);

        $validated = $request->validate([
            'phone' => ['required', 'string', 'min:7', 'max:32'],
            'message' => ['nullable', 'string', 'max:4096'],
            'media_url' => ['nullable', 'url', 'max:1000'],
            'media_type' => ['nullable', 'in:image,document,audio'],
            'media_filename' => ['nullable', 'string', 'max:255'],
            'sucursal_id' => ['nullable', 'integer'],
            'name' => ['nullable', 'string', 'max:255'],
            'sync' => ['nullable', 'boolean'],
        ]);

        if (empty($validated['message']) && empty($validated['media_url'])) {
            return response()->json(['message' => 'Debes enviar message o media_url.'], 422);
        }

        $sucursalId = $apiKey->sucursal_id ?? ($validated['sucursal_id'] ?? null);

        $result = $this->crmInbox->startOrSendToPhone(
            $apiKey->empresa_id,
            $sucursalId ? (int) $sucursalId : null,
            (string) $validated['phone'],
            (string) ($validated['message'] ?? ''),
            null,
            [
                'name' => $validated['name'] ?? null,
                'media_url' => $validated['media_url'] ?? null,
                'media_type' => $validated['media_type'] ?? null,
                'media_filename' => $validated['media_filename'] ?? null,
                'sync' => $validated['sync'] ?? true,
            ]
        );

        return response()->json([
            'ok' => true,
            'conversation' => $result['conversation'],
            'message' => $result['message'],
        ], 201);
    }

    public function updateConversation(Request $request, int $id): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $conversation = $this->findConversationForKey($apiKey, $id);

        if (! $conversation) {
            return response()->json(['message' => 'Conversación no encontrada.'], 404);
        }

        $validated = $request->validate([
            'status' => ['nullable', 'in:open,pending,resolved'],
            'assigned_user_id' => ['nullable', 'integer'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:60'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer'],
        ]);

        $updates = [];
        if (array_key_exists('status', $validated)) {
            $updates['status'] = $validated['status'];
        }
        if (array_key_exists('assigned_user_id', $validated)) {
            $updates['assigned_user_id'] = $validated['assigned_user_id'];
        }
        if ($updates !== []) {
            $conversation->update($updates);
        }

        if (array_key_exists('tag_ids', $validated)) {
            $validIds = CrmTag::where('empresa_id', $apiKey->empresa_id)
                ->whereIn('id', $validated['tag_ids'])
                ->pluck('id')
                ->all();
            $conversation->tags()->sync($validIds);
        } elseif (array_key_exists('tags', $validated)) {
            $tagIds = [];
            foreach ($validated['tags'] as $tagName) {
                $clean = trim($tagName);
                if ($clean === '') {
                    continue;
                }
                $tag = CrmTag::firstOrCreate(
                    ['empresa_id' => $apiKey->empresa_id, 'name' => $clean],
                    ['color' => '#3b82f6']
                );
                $tagIds[] = $tag->id;
            }
            $conversation->tags()->sync($tagIds);
        }

        $this->crmInbox->notifyConversationUpdated($conversation);

        return response()->json([
            'ok' => true,
            'conversation' => $conversation->fresh(['contact', 'tags:id,name,color', 'assignedUser:id,name']),
        ]);
    }

    public function upsertContact(Request $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);

        $validated = $request->validate([
            'phone' => ['required', 'string', 'min:7', 'max:32'],
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'external_ref' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'custom_fields' => ['nullable', 'array'],
            'sucursal_id' => ['nullable', 'integer'],
        ]);

        $empresa = Empresa::find($apiKey->empresa_id);
        $countryCode = $empresa?->pais?->codigo_telefonico ?? '+58';
        $formattedPhone = WhatsAppService::formatPhoneNumber((string) $validated['phone'], $countryCode);

        $contact = CrmContact::updateOrCreate(
            ['empresa_id' => $apiKey->empresa_id, 'phone' => $formattedPhone],
            array_filter([
                'sucursal_id' => $apiKey->sucursal_id ?? ($validated['sucursal_id'] ?? null),
                'name' => $validated['name'] ?? null,
                'email' => $validated['email'] ?? null,
                'external_ref' => $validated['external_ref'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'custom_fields' => $validated['custom_fields'] ?? null,
            ], fn ($v) => $v !== null)
        );

        return response()->json([
            'ok' => true,
            'contact' => $contact,
        ]);
    }

    private function apiKey(Request $request): CrmApiKey
    {
        /** @var CrmApiKey $apiKey */
        $apiKey = $request->attributes->get('crm_api_key');

        return $apiKey;
    }

    private function findConversationForKey(CrmApiKey $apiKey, int $id): ?CrmConversation
    {
        return CrmConversation::query()
            ->where('id', $id)
            ->where('empresa_id', $apiKey->empresa_id)
            ->when($apiKey->sucursal_id !== null, fn ($q) => $q->where('sucursal_id', $apiKey->sucursal_id))
            ->first();
    }
}
