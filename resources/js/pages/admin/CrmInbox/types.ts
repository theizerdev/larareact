export interface CrmAgent {
    id: number;
    name: string;
    email: string;
    sucursal_id: number | null;
    availability: 'available' | 'unavailable';
    max_open_conversations: number;
    open_conversations: number;
}

export interface CrmSucursal {
    id: number;
    nombre: string;
    direccion?: string | null;
    latitud?: number | string | null;
    longitud?: number | string | null;
    whatsapp_instance: string | null;
    whatsapp_status: string | null;
    whatsapp_phone: string | null;
}

export interface CrmTag {
    id: number;
    empresa_id: number;
    name: string;
    color: string;
}

export interface CrmQuickReply {
    id: number;
    empresa_id: number;
    sucursal_id: number | null;
    shortcut: string;
    title: string;
    body: string;
}

export interface CrmContact {
    id: number;
    empresa_id: number;
    sucursal_id: number | null;
    phone: string;
    name: string | null;
    email: string | null;
    custom_fields: Record<string, unknown> | null;
    notes: string | null;
    external_ref: string | null;
    last_interaction_at: string | null;
    pipeline_stage?: 'lead' | 'qualified' | 'proposal' | 'won' | 'lost';
    pipeline_lost_reason?: string | null;
    pipeline_updated_at?: string | null;
}

export type ConversationStatus = 'open' | 'pending' | 'resolved';
export type WorkflowStatus =
    | 'new'
    | 'in_progress'
    | 'waiting_customer'
    | 'waiting_internal'
    | 'resolved';

export interface CrmConversation {
    id: number;
    empresa_id: number;
    sucursal_id: number | null;
    instance_name: string | null;
    channel: string;
    contact_id: number;
    assigned_user_id: number | null;
    status: ConversationStatus;
    workflow_status: WorkflowStatus;
    workflow_status_entered_at: string | null;
    resolution_reason: string | null;
    resolved_at: string | null;
    first_customer_message_at: string | null;
    first_agent_response_at: string | null;
    waiting_customer_minutes: number;
    waiting_internal_minutes: number;
    reopens_count: number;
    unread_count: number;
    last_message_preview: string | null;
    last_message_at: string | null;
    last_customer_message_at?: string | null;
    last_agent_reply_at?: string | null;
    updated_at: string;
    bot_paused?: boolean;
    bot_paused_until?: string | null;
    bot_state?: string | null;
    contact: CrmContact;
    tags: CrmTag[];
    assigned_user: { id: number; name: string } | null;
    sucursal?: { id: number; nombre: string } | null;
}

export interface CrmReplyPreview {
    id: number;
    direction: 'inbound' | 'outbound' | 'internal_note' | 'system';
    body: string | null;
    message_type: 'text' | 'image' | 'document' | 'audio' | 'note' | 'system_event' | 'location';
    media_filename: string | null;
    sender_user_id?: number | null;
}

export interface CrmMessageReaction {
    emoji: string;
    by: 'agent' | 'customer';
    user_id?: number | null;
    name?: string | null;
}

export interface CrmMessage {
    id: number;
    conversation_id: number;
    whatsapp_message_id: number | null;
    external_message_id: string | null;
    reply_to_message_id?: number | null;
    direction: 'inbound' | 'outbound' | 'internal_note' | 'system';
    sender_user_id: number | null;
    message_type: 'text' | 'image' | 'document' | 'audio' | 'note' | 'system_event' | 'location';
    body: string | null;
    media_path: string | null;
    media_url: string | null;
    media_mime: string | null;
    media_filename: string | null;
    status: 'queued' | 'sent' | 'delivered' | 'read' | 'failed';
    metadata: Record<string, unknown> | null;
    created_at: string;
    sender?: { id: number; name: string } | null;
    reply_to?: CrmReplyPreview | null;
}

export interface CrmScheduledMessage {
    id: number;
    conversation_id: number;
    sender_user_id: number | null;
    reply_to_message_id: number | null;
    body: string;
    scheduled_for: string;
    status: 'pending' | 'processing' | 'sent' | 'failed' | 'cancelled';
    attempt_count?: number;
    error_message?: string | null;
    sender?: { id: number; name: string } | null;
    reply_to?: CrmReplyPreview | null;
}

export interface CrmPresenceMember {
    id: number;
    name: string;
}

export interface CrmSlaConfig {
    warning_minutes: number;
    critical_minutes: number;
}

export interface FixSaleClienteContext {
    id: number;
    nombre: string;
    telefono: string | null;
    email: string | null;
    direccion: string | null;
    limite_credito: number;
    saldo_pendiente: number;
}

export interface FixSaleOrdenReparacionContext {
    id: number;
    numero_orden: string;
    dispositivo: string;
    estado_orden: string;
    estado_label: string;
    costo_estimado: number;
    saldo_restante: number;
    fecha_recepcion: string | null;
    url: string;
    tracking_url: string;
}

export interface FixSaleVentaContext {
    id: number;
    codigo_ticket: string;
    total: number;
    metodo_pago: string | null;
    estado: string | null;
    es_credito: boolean;
    saldo_credito: number;
    fecha: string | null;
}

export interface FixSaleContextData {
    cliente: FixSaleClienteContext | null;
    ordenes_reparacion: FixSaleOrdenReparacionContext[];
    ventas_recientes: FixSaleVentaContext[];
    conversation_history?: CrmConversationHistoryItem[];
    bot_drafts?: CrmBotDraft[];
}

export interface CrmBotDraft {
    id: number;
    type: 'sale' | 'repair';
    status: 'draft' | 'attended' | 'no_show' | 'cancelled' | 'converted';
    payload: Record<string, unknown>;
    converted_record_id: number | null;
    created_at: string;
}

export interface CrmConversationHistoryItem {
    id: number;
    status: ConversationStatus;
    workflow_status: WorkflowStatus;
    last_message_at: string | null;
    last_message_preview: string | null;
    resolution_reason: string | null;
    messages_count: number;
    sucursal?: { id: number; nombre: string } | null;
    assigned_user?: { id: number; name: string } | null;
}

export interface FixSaleWhatsAppTemplate {
    id: number;
    nombre: string;
    categoria: string | null;
    contenido: string;
}

export type BotActionType =
    | 'reply'
    | 'repair_status'
    | 'catalog_search'
    | 'branch_info'
    | 'lead_capture'
    | 'sale_draft'
    | 'handoff_human';

export type BotMatchType = 'contains' | 'exact' | 'starts_with' | 'regex';

export interface CrmBotMenuOption {
    key: string;
    label: string;
    action_type: BotActionType;
    response_text?: string;
}

export interface CrmBotSettingRecord {
    id?: number;
    empresa_id: number;
    sucursal_id: number | null;
    is_enabled: boolean;
    bot_name: string;
    welcome_message: string;
    welcome_cooldown_hours: number;
    off_hours_enabled: boolean;
    off_hours_message: string;
    working_hours_start: string;
    working_hours_end: string;
    working_days: number[];
    fallback_enabled: boolean;
    fallback_message: string;
    handoff_message: string;
    human_pause_minutes: number;
    max_bot_replies_per_hour: number;
    reply_cooldown_seconds: number;
    menu_options: CrmBotMenuOption[];
    budget_reminder_enabled?: boolean;
    budget_reminder_hours?: number;
    budget_reminder_message?: string | null;
    pickup_reminder_enabled?: boolean;
    pickup_reminder_days?: number;
    pickup_reminder_message?: string | null;
    csat_enabled?: boolean;
    csat_delay_hours?: number;
    csat_message?: string | null;
    auto_assign_enabled?: boolean;
    auto_assign_agent_ids?: number[] | null;
    sla_warning_minutes?: number;
    sla_critical_minutes?: number;
}

export interface CrmCsatSummary {
    total_responses: number;
    average_rating: number;
    distribution: Record<string, number>;
    by_technician: {
        tecnico_id: number;
        nombre: string;
        average: number;
        count: number;
    }[];
    by_branch: {
        sucursal_id: number;
        nombre: string;
        average: number;
        count: number;
    }[];
    recent: {
        id: number;
        orden_id: number;
        numero_orden: string;
        tecnico_nombre: string | null;
        sucursal_nombre: string | null;
        rating: number;
        comment: string | null;
        responded_at: string | null;
    }[];
    followups_sent: {
        budget_reminder: number;
        pickup_reminder: number;
        csat_survey: number;
    };
    followups_failed: number;
}

export interface CrmBotRuleRecord {
    id: number;
    empresa_id: number;
    sucursal_id: number | null;
    name: string;
    keywords: string[];
    match_type: BotMatchType;
    action_type: BotActionType;
    response_text: string | null;
    assign_tag_id: number | null;
    assign_user_id: number | null;
    priority: number;
    is_active: boolean;
    hits_count: number;
    tag?: CrmTag | null;
    assigned_user?: { id: number; name: string } | null;
}

export interface CrmBotSimulationResult {
    matched: boolean;
    bot_enabled: boolean;
    reply: string | null;
    source: string | null;
    action: string | null;
    next_state: string | null;
    pause_bot: boolean;
    internal_note: string | null;
}

export interface CrmApiKeyRecord {
    id: number;
    name: string;
    key_prefix: string;
    scopes: string[];
    is_active: boolean;
    last_used_at: string | null;
    created_at: string;
    sucursal?: { id: number; nombre: string } | null;
}

export interface CrmWebhookDeliveryRecord {
    id: number;
    webhook_id: number;
    event: string;
    payload: Record<string, unknown>;
    response_status: number | null;
    response_body: string | null;
    attempt: number;
    succeeded: boolean;
    created_at: string;
}

export interface CrmWebhookRecord {
    id: number;
    name: string;
    url: string;
    secret_masked?: string;
    events: string[];
    is_active: boolean;
    failure_count: number;
    deliveries_count?: number;
    deliveries?: CrmWebhookDeliveryRecord[];
    sucursal?: { id: number; nombre: string } | null;
}

export type ConversationTab = 'all' | 'mine' | 'unassigned' | 'new' | 'due_soon' | 'waiting' | 'resolved';

export interface ConversationCounts {
    all: number;
    mine: number;
    unassigned: number;
    resolved: number;
    unread_total: number;
    new: number;
    due_soon: number;
    waiting: number;
}
