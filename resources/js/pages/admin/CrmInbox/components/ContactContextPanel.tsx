import { Link } from '@inertiajs/react';
import { ExternalLink, Plus, Save, UserCheck, Wrench, Zap } from 'lucide-react';
import React, { useEffect, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import type {
    CrmContact,
    CrmQuickReply,
    CrmTag,
    FixSaleContextData,
} from '../types';

interface ContactContextPanelProps {
    contact: CrmContact | null;
    fixSaleContext: FixSaleContextData | null;
    loadingContext: boolean;
    tags: CrmTag[];
    quickReplies: CrmQuickReply[];
    onSaveContact: (payload: {
        name: string;
        email: string;
        notes: string;
        external_ref: string;
    }) => Promise<void>;
    onCreateTag: (name: string, color: string) => Promise<void>;
    onCreateQuickReply: (shortcut: string, title: string, body: string) => Promise<void>;
    onDeleteQuickReply: (id: number) => Promise<void>;
}

export default function ContactContextPanel({
    contact,
    fixSaleContext,
    loadingContext,
    tags,
    quickReplies,
    onSaveContact,
    onCreateTag,
    onCreateQuickReply,
    onDeleteQuickReply,
}: ContactContextPanelProps) {
    const [name, setName] = useState('');
    const [email, setEmail] = useState('');
    const [notes, setNotes] = useState('');
    const [externalRef, setExternalRef] = useState('');
    const [saving, setSaving] = useState(false);

    const [newTagName, setNewTagName] = useState('');
    const [newTagColor, setNewTagColor] = useState('#3b82f6');

    const [qrShortcut, setQrShortcut] = useState('');
    const [qrTitle, setQrTitle] = useState('');
    const [qrBody, setQrBody] = useState('');

    useEffect(() => {
        setName(contact?.name ?? '');
        setEmail(contact?.email ?? '');
        setNotes(contact?.notes ?? '');
        setExternalRef(contact?.external_ref ?? '');
    }, [contact]);

    if (!contact) {
        return (
            <div className="flex h-full items-center justify-center border-l bg-card p-6 text-center text-xs text-muted-foreground">
                Ficha CRM y contexto de FixSale aparecerán aquí al seleccionar un chat.
            </div>
        );
    }

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        setSaving(true);
        try {
            await onSaveContact({ name, email, notes, external_ref: externalRef });
        } finally {
            setSaving(false);
        }
    };

    const handleAddTag = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!newTagName.trim()) return;
        await onCreateTag(newTagName.trim(), newTagColor);
        setNewTagName('');
    };

    const handleAddQuickReply = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!qrShortcut.trim() || !qrTitle.trim() || !qrBody.trim()) return;
        await onCreateQuickReply(qrShortcut.trim(), qrTitle.trim(), qrBody.trim());
        setQrShortcut('');
        setQrTitle('');
        setQrBody('');
    };

    return (
        <div className="flex h-full flex-col border-l bg-card overflow-y-auto divide-y">
            {/* Ficha CRM editable */}
            <form onSubmit={handleSave} className="p-3.5 space-y-2.5">
                <div className="flex items-center justify-between">
                    <h3 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                        Ficha del Contacto
                    </h3>
                    <Button type="submit" size="sm" variant="outline" className="h-7 gap-1 text-xs" disabled={saving}>
                        <Save className="size-3" />
                        Guardar
                    </Button>
                </div>

                <div className="space-y-1">
                    <Label className="text-[11px]">Teléfono</Label>
                    <Input value={contact.phone} disabled className="h-7 text-xs bg-muted" />
                </div>

                <div className="space-y-1">
                    <Label className="text-[11px]">Nombre</Label>
                    <Input
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        placeholder="Nombre del contacto"
                        className="h-7 text-xs"
                    />
                </div>

                <div className="space-y-1">
                    <Label className="text-[11px]">Correo</Label>
                    <Input
                        type="email"
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                        placeholder="cliente@correo.com"
                        className="h-7 text-xs"
                    />
                </div>

                <div className="space-y-1">
                    <Label className="text-[11px]">Referencia Externa (external_ref)</Label>
                    <Input
                        value={externalRef}
                        onChange={(e) => setExternalRef(e.target.value)}
                        placeholder="ID WispHub / E-commerce"
                        className="h-7 text-xs"
                    />
                </div>

                <div className="space-y-1">
                    <Label className="text-[11px]">Notas CRM</Label>
                    <Textarea
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        rows={2}
                        placeholder="Preferencias o contexto del cliente..."
                        className="text-xs resize-none"
                    />
                </div>
            </form>

            {/* Bloque Contexto FixSale */}
            <div className="p-3.5 space-y-2.5">
                <div className="flex items-center gap-1.5">
                    <Wrench className="size-3.5 text-primary" />
                    <h3 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                        Contexto FixSale
                    </h3>
                </div>

                {loadingContext ? (
                    <p className="text-xs text-muted-foreground">Buscando coincidencias...</p>
                ) : (
                    <>
                        {fixSaleContext?.cliente ? (
                            <div className="rounded-lg border bg-emerald-500/5 border-emerald-500/30 p-2.5 space-y-1 text-xs">
                                <div className="flex items-center gap-1.5 font-semibold text-emerald-700 dark:text-emerald-400">
                                    <UserCheck className="size-3.5" />
                                    {fixSaleContext.cliente.nombre}
                                </div>
                                <p className="text-muted-foreground">
                                    Saldo pendiente: ${fixSaleContext.cliente.saldo_pendiente.toFixed(2)}
                                </p>
                            </div>
                        ) : (
                            <p className="text-xs text-muted-foreground">
                                Teléfono no registrado aún como Cliente en FixSale.
                            </p>
                        )}

                        <div className="space-y-1.5">
                            <p className="text-[11px] font-medium text-muted-foreground">
                                Órdenes de Reparación ({fixSaleContext?.ordenes_reparacion?.length ?? 0})
                            </p>
                            {fixSaleContext?.ordenes_reparacion?.length ? (
                                fixSaleContext.ordenes_reparacion.map((orden) => (
                                    <Link
                                        key={orden.id}
                                        href={orden.url}
                                        className="block rounded-lg border p-2 text-xs hover:bg-muted/60 transition-colors space-y-1"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-semibold text-primary">
                                                #{orden.numero_orden}
                                            </span>
                                            <ExternalLink className="size-3 text-muted-foreground" />
                                        </div>
                                        <p className="truncate font-medium">{orden.dispositivo || 'Equipo'}</p>
                                        <div className="flex items-center justify-between gap-1">
                                            <Badge variant="secondary" className="text-[10px]">
                                                {orden.estado_label}
                                            </Badge>
                                            <span className="text-[11px] text-muted-foreground">
                                                ${orden.costo_estimado.toFixed(2)}
                                            </span>
                                        </div>
                                    </Link>
                                ))
                            ) : (
                                <p className="text-[11px] text-muted-foreground">Sin órdenes vinculadas.</p>
                            )}
                        </div>
                    </>
                )}
            </div>

            {/* Gestión rápida de Etiquetas */}
            <div className="p-3.5 space-y-2">
                <h3 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                    Etiquetas ({tags.length})
                </h3>
                <div className="flex flex-wrap gap-1">
                    {tags.map((t) => (
                        <span
                            key={t.id}
                            className="rounded px-2 py-0.5 text-[11px] font-medium text-white"
                            style={{ backgroundColor: t.color }}
                        >
                            {t.name}
                        </span>
                    ))}
                </div>
                <form onSubmit={handleAddTag} className="flex items-center gap-1.5">
                    <Input
                        value={newTagName}
                        onChange={(e) => setNewTagName(e.target.value)}
                        placeholder="Nueva etiqueta"
                        className="h-7 text-xs flex-1"
                    />
                    <input
                        type="color"
                        value={newTagColor}
                        onChange={(e) => setNewTagColor(e.target.value)}
                        className="h-7 w-8 rounded border p-0.5 cursor-pointer"
                    />
                    <Button type="submit" size="sm" variant="outline" className="h-7 px-2">
                        <Plus className="size-3.5" />
                    </Button>
                </form>
            </div>

            {/* Respuestas Rápidas */}
            <div className="p-3.5 space-y-2">
                <div className="flex items-center gap-1.5">
                    <Zap className="size-3.5 text-amber-500" />
                    <h3 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                        Respuestas Rápidas (/)
                    </h3>
                </div>
                <div className="space-y-1 max-h-36 overflow-y-auto">
                    {quickReplies.map((qr) => (
                        <div
                            key={qr.id}
                            className="flex items-center justify-between gap-2 rounded border px-2 py-1 text-[11px]"
                        >
                            <div className="min-w-0">
                                <span className="font-semibold text-primary">{qr.shortcut}</span> · {qr.title}
                            </div>
                            <button
                                type="button"
                                onClick={() => onDeleteQuickReply(qr.id)}
                                className="text-muted-foreground hover:text-destructive text-[10px]"
                            >
                                Eliminar
                            </button>
                        </div>
                    ))}
                </div>
                <form onSubmit={handleAddQuickReply} className="space-y-1.5 pt-1">
                    <div className="grid grid-cols-2 gap-1.5">
                        <Input
                            value={qrShortcut}
                            onChange={(e) => setQrShortcut(e.target.value)}
                            placeholder="/horario"
                            className="h-7 text-xs"
                        />
                        <Input
                            value={qrTitle}
                            onChange={(e) => setQrTitle(e.target.value)}
                            placeholder="Título"
                            className="h-7 text-xs"
                        />
                    </div>
                    <Textarea
                        value={qrBody}
                        onChange={(e) => setQrBody(e.target.value)}
                        rows={2}
                        placeholder="Hola {{nombre}}, en {{empresa}} te atendemos..."
                        className="text-xs resize-none"
                    />
                    <Button type="submit" size="sm" variant="outline" className="h-7 w-full text-xs">
                        Guardar respuesta rápida
                    </Button>
                </form>
            </div>
        </div>
    );
}
