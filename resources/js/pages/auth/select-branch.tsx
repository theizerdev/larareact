import { Head, Link, useForm } from '@inertiajs/react';
import { Building2, Check, Globe, LogOut, MapPin, Phone, Store } from 'lucide-react';
import React from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslate } from '@/hooks/use-translate';
import { cn } from '@/lib/utils';
import { logout } from '@/routes';

interface SucursalOption {
    id: number;
    nombre: string;
    direccion?: string | null;
    telefono?: string | null;
    is_primary: boolean;
}

interface Props {
    empresa: {
        nombre: string;
        logo?: string | null;
        direccion?: string | null;
    };
    user: {
        name: string;
        email: string;
    };
    sucursales: SucursalOption[];
    isCompanyAdmin: boolean;
    currentSucursalId: number | null;
}

export default function SelectBranch({
    empresa,
    user,
    sucursales,
    isCompanyAdmin,
    currentSucursalId,
}: Props) {
    const { __ } = useTranslate();
    const defaultSelected =
        currentSucursalId ??
        sucursales.find((s) => s.is_primary)?.id ??
        sucursales[0]?.id ??
        null;

    const { data, setData, post, processing, errors } = useForm<{ sucursal_id: number | null }>({
        sucursal_id: defaultSelected,
    });

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        post('/select-branch');
    };

    return (
        <>
            <Head title={__('Seleccionar Sucursal')} />

            <form onSubmit={handleSubmit} className="space-y-4">
                <div className="rounded-xl border border-indigo-200/70 bg-indigo-50/70 p-3.5 dark:border-indigo-900/50 dark:bg-indigo-950/30">
                    <div className="flex items-start gap-3">
                        <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-600 text-white shadow-xs">
                            <Building2 className="h-4 w-4" />
                        </div>
                        <div className="min-w-0">
                            <p className="truncate text-sm font-bold text-foreground">
                                {empresa.nombre}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {__('Hola :name, selecciona la sucursal a la que vas a ingresar.', { name: user.name })}
                            </p>
                        </div>
                    </div>
                </div>

                <div className="max-h-72 space-y-2 overflow-y-auto pr-1">
                    {isCompanyAdmin && (
                        <button
                            type="button"
                            onClick={() => setData('sucursal_id', null)}
                            className={cn(
                                'flex w-full items-center justify-between gap-3 rounded-xl border p-3 text-left transition-all',
                                data.sucursal_id === null
                                    ? 'border-primary bg-primary/10 ring-1 ring-primary'
                                    : 'border-border bg-card hover:bg-muted/50',
                            )}
                        >
                            <div className="flex min-w-0 items-start gap-2.5">
                                <Globe className="mt-0.5 h-4 w-4 shrink-0 text-primary" />
                                <div className="min-w-0">
                                    <p className="text-sm font-semibold text-foreground">
                                        {__('Todas las sucursales')}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {__('Vista global consolidada de la empresa')}
                                    </p>
                                </div>
                            </div>
                            {data.sucursal_id === null && (
                                <Check className="h-4 w-4 shrink-0 text-primary" />
                            )}
                        </button>
                    )}

                    {sucursales.map((sucursal) => {
                        const isSelected = data.sucursal_id === sucursal.id;

                        return (
                            <button
                                key={sucursal.id}
                                type="button"
                                onClick={() => setData('sucursal_id', sucursal.id)}
                                className={cn(
                                    'flex w-full items-center justify-between gap-3 rounded-xl border p-3 text-left transition-all',
                                    isSelected
                                        ? 'border-primary bg-primary/10 ring-1 ring-primary'
                                        : 'border-border bg-card hover:bg-muted/50',
                                )}
                            >
                                <div className="flex min-w-0 items-start gap-2.5">
                                    <Store
                                        className={cn(
                                            'mt-0.5 h-4 w-4 shrink-0',
                                            isSelected ? 'text-primary' : 'text-muted-foreground',
                                        )}
                                    />
                                    <div className="min-w-0 flex-1 space-y-0.5">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="break-words text-sm font-semibold text-foreground">
                                                {sucursal.nombre}
                                            </span>
                                            {sucursal.is_primary && (
                                                <Badge variant="secondary" className="text-[10px]">
                                                    {__('Principal')}
                                                </Badge>
                                            )}
                                        </div>
                                        {sucursal.direccion && (
                                            <p className="flex items-start gap-1 text-xs text-muted-foreground">
                                                <MapPin className="mt-0.5 h-3 w-3 shrink-0" />
                                                <span className="line-clamp-2 break-words leading-snug">{sucursal.direccion}</span>
                                            </p>
                                        )}
                                        {sucursal.telefono && (
                                            <p className="flex items-center gap-1 text-[11px] text-muted-foreground">
                                                <Phone className="h-3 w-3 shrink-0" />
                                                <span>{sucursal.telefono}</span>
                                            </p>
                                        )}
                                    </div>
                                </div>
                                {isSelected && (
                                    <Check className="h-4 w-4 shrink-0 text-primary" />
                                )}
                            </button>
                        );
                    })}
                </div>

                {errors.sucursal_id && (
                    <p className="text-xs font-medium text-destructive">{errors.sucursal_id}</p>
                )}

                <Button
                    type="submit"
                    className="w-full"
                    disabled={processing || (!isCompanyAdmin && data.sucursal_id === null)}
                >
                    {processing && <Spinner className="mr-2 h-4 w-4" />}
                    {__('Ingresar a la sucursal')}
                </Button>

                <div className="flex items-center justify-between pt-1 text-xs text-muted-foreground">
                    <span className="truncate">{user.email}</span>
                    <Link
                        href={logout()}
                        method="post"
                        as="button"
                        className="inline-flex items-center gap-1 font-medium text-muted-foreground hover:text-foreground"
                    >
                        <LogOut className="h-3.5 w-3.5" />
                        {__('Cerrar sesión')}
                    </Link>
                </div>
            </form>
        </>
    );
}
