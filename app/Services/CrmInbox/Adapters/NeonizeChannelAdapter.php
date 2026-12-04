<?php

namespace App\Services\CrmInbox\Adapters;

use App\Services\CrmInbox\Contracts\ChannelAdapterInterface;
use App\Services\WhatsAppService;

class NeonizeChannelAdapter implements ChannelAdapterInterface
{
    private function resolveService(int $empresaId, ?int $sucursalId): WhatsAppService
    {
        if ($sucursalId) {
            return WhatsAppService::forSucursal($sucursalId);
        }

        return WhatsAppService::forCompany($empresaId);
    }

    public function sendText(
        int $empresaId,
        ?int $sucursalId,
        string $phone,
        string $message,
        array $options = []
    ): array {
        $wa = $this->resolveService($empresaId, $sucursalId);
        $sync = (bool) ($options['sync'] ?? true);
        $instance = $options['instance'] ?? null;
        $variables = $options['variables'] ?? [];

        $res = $wa->sendText($phone, $message, $variables, $sync, $instance, $options);

        return $this->normalizeResponse($res, $wa->getInstanceName(), $sync);
    }

    public function sendMedia(
        int $empresaId,
        ?int $sucursalId,
        string $phone,
        string $filePathOrUrl,
        string $mediaType,
        string $caption = '',
        array $options = []
    ): array {
        $wa = $this->resolveService($empresaId, $sucursalId);
        $instance = $options['instance'] ?? null;
        $sync = (bool) ($options['sync'] ?? true);

        if (str_starts_with($filePathOrUrl, 'http://') || str_starts_with($filePathOrUrl, 'https://')) {
            $res = $wa->sendMedia($phone, $filePathOrUrl, $caption, $options['variables'] ?? [], $sync, $instance);
        } else {
            $res = $wa->sendLocalMedia($phone, $filePathOrUrl, $mediaType, $caption, $options['variables'] ?? [], $instance, $options);
        }

        return $this->normalizeResponse($res, $wa->getInstanceName(), $sync);
    }

    public function sendReaction(
        int $empresaId,
        ?int $sucursalId,
        string $phone,
        string $targetMessageId,
        string $emoji,
        bool $targetFromMe = false,
        array $options = []
    ): array {
        $wa = $this->resolveService($empresaId, $sucursalId);
        $instance = $options['instance'] ?? null;

        return $wa->sendReaction($phone, $targetMessageId, $emoji, $targetFromMe, $instance);
    }

    public function sendLocation(
        int $empresaId,
        ?int $sucursalId,
        string $phone,
        float $latitude,
        float $longitude,
        string $name = '',
        string $address = '',
        array $options = []
    ): array {
        $wa = $this->resolveService($empresaId, $sucursalId);
        $instance = $options['instance'] ?? null;
        $url = $options['url'] ?? null;

        $res = $wa->sendLocation($phone, $latitude, $longitude, $name, $address, $url, $instance);

        return $this->normalizeResponse($res, $wa->getInstanceName(), true);
    }

    public function getHealth(int $empresaId, ?int $sucursalId): array
    {
        $wa = $this->resolveService($empresaId, $sucursalId);
        $status = $wa->getStatus() ?? [];

        return [
            'channel' => 'whatsapp',
            'engine' => $status['engine'] ?? 'python-neonize',
            'instance_name' => $wa->getInstanceName(),
            'connected' => (bool) ($status['isConnected'] ?? false),
            'connection_state' => $status['connectionState'] ?? 'DISCONNECTED',
            'phone_number' => $status['phoneNumber'] ?? null,
            'push_name' => $status['pushName'] ?? null,
        ];
    }

    /**
     * Normaliza la respuesta del motor Python/WhatsAppService para CRMInbox.
     *
     * @param  array<string, mixed>|null  $res
     */
    private function normalizeResponse(?array $res, string $instanceName, bool $sync): array
    {
        if (! is_array($res)) {
            return [
                'success' => false,
                'external_message_id' => null,
                'whatsapp_message_id' => null,
                'status' => 'failed',
                'instance_name' => $instanceName,
                'error' => 'El servicio de WhatsApp no respondió.',
            ];
        }

        $success = (bool) ($res['success'] ?? ! empty($res['messageId']) || ! empty($res['data']['key']['id']) || ! empty($res['queued']));
        $extId = $res['data']['key']['id'] ?? $res['messageId'] ?? null;
        $isQueued = (bool) ($res['queued'] ?? (! $sync && $success));

        return [
            'success' => $success,
            'external_message_id' => $extId ? (string) $extId : null,
            'whatsapp_message_id' => isset($res['local_message_id']) ? (int) $res['local_message_id'] : null,
            'status' => ! $success ? 'failed' : ($isQueued ? 'queued' : 'sent'),
            'instance_name' => $instanceName,
            'error' => $success ? null : (string) ($res['error'] ?? $res['detail'] ?? 'Error al enviar mensaje.'),
        ];
    }
}
