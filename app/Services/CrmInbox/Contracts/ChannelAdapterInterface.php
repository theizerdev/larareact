<?php

namespace App\Services\CrmInbox\Contracts;

interface ChannelAdapterInterface
{
    /**
     * Envía un mensaje de texto al contacto a través del canal.
     *
     * @return array{
     *   success: bool,
     *   external_message_id: ?string,
     *   whatsapp_message_id: ?int,
     *   status: string,
     *   instance_name: ?string,
     *   error: ?string
     * }
     */
    public function sendText(
        int $empresaId,
        ?int $sucursalId,
        string $phone,
        string $message,
        array $options = []
    ): array;

    /**
     * Envía un archivo multimedia (imagen, documento o audio) a través del canal.
     *
     * @return array{
     *   success: bool,
     *   external_message_id: ?string,
     *   whatsapp_message_id: ?int,
     *   status: string,
     *   instance_name: ?string,
     *   error: ?string
     * }
     */
    public function sendMedia(
        int $empresaId,
        ?int $sucursalId,
        string $phone,
        string $filePathOrUrl,
        string $mediaType,
        string $caption = '',
        array $options = []
    ): array;

    /**
     * Envía o elimina una reacción emoji en un mensaje existente.
     *
     * @return array<string, mixed>
     */
    public function sendReaction(
        int $empresaId,
        ?int $sucursalId,
        string $phone,
        string $targetMessageId,
        string $emoji,
        bool $targetFromMe = false,
        array $options = []
    ): array;

    /**
     * Envía una ubicación geográfica (latitud/longitud) al contacto.
     *
     * @return array{
     *   success: bool,
     *   external_message_id: ?string,
     *   whatsapp_message_id: ?int,
     *   status: string,
     *   instance_name: ?string,
     *   error: ?string
     * }
     */
    public function sendLocation(
        int $empresaId,
        ?int $sucursalId,
        string $phone,
        float $latitude,
        float $longitude,
        string $name = '',
        string $address = '',
        array $options = []
    ): array;

    /**
     * Consulta el estado de conexión de la instancia del canal.
     *
     * @return array<string, mixed>
     */
    public function getHealth(int $empresaId, ?int $sucursalId): array;
}
