import { usePage } from '@inertiajs/react';
import {
    ArrowLeftRight,
    Building2,
    Check,
    Globe,
    Loader2,
    MapPin,
    RotateCcw,
    Search,
    Store,
} from 'lucide-react';
import React, { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

interface SucursalOption {
    id: number;
    nombre: string;
    direccion?: string | null;
    status?: string | boolean | null;
}

interface EmpresaOption {
    id: number;
    nombre: string;
    razon_social?: string | null;
    status?: string | boolean | null;
    sucursales: SucursalOption[];
}

interface AvailableSucursalOption {
    id: number;
    nombre: string;
    direccion?: string | null;
    telefono?: string | null;
    is_primary?: boolean;
}

interface TenantContextProp {
    is_super_admin: boolean;
    is_company_admin?: boolean;
    is_switched: boolean;
    can_switch_branch?: boolean;
    empresa_id: number | null;
    empresa_nombre: string;
    sucursal_id: number | null;
    sucursal_nombre: string | null;
    available_sucursales?: AvailableSucursalOption[];
}

function getCsrfToken(): string {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta?.getAttribute('content') || '';
}

export default function SuperAdminTenantSwitcher() {
    const page = usePage();
    const ctx = (page.props as any)?.tenant_context as TenantContextProp | undefined;

    const [open, setOpen] = useState(false);
    const [loading, setLoading] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [empresas, setEmpresas] = useState<EmpresaOption[]>([]);
    const [search, setSearch] = useState('');
    const [selectedEmpresaId, setSelectedEmpresaId] = useState<number | null>(null);
    const [selectedSucursalId, setSelectedSucursalId] = useState<number | null>(null);
    const [branchDialogOpen, setBranchDialogOpen] = useState(false);
    const [branchSearch, setBranchSearch] = useState('');
    const [activeBranchId, setActiveBranchId] = useState<number | null>(ctx?.sucursal_id ?? null);

    const isSuperAdmin = Boolean(ctx?.is_super_admin);
    const isCompanyAdmin = Boolean(ctx?.is_company_admin);
    const canSwitchBranch = !isSuperAdmin && Boolean(ctx?.can_switch_branch);
    const availableSucursales = useMemo(
        () => ctx?.available_sucursales ?? [],
        [ctx?.available_sucursales],
    );
    const isSwitched = Boolean(ctx?.is_switched);

    useEffect(() => {
        if (!open || !isSuperAdmin) return;

        let cancelled = false;
        const loadOptions = async () => {
            setLoading(true);
            try {
                const res = await fetch('/admin/superadmin/tenant-switch/options', {
                    headers: { Accept: 'application/json' },
                });
                if (!res.ok) {
                    throw new Error('No se pudieron cargar las empresas.');
                }
                const data = await res.json();
                if (cancelled) return;

                const list: EmpresaOption[] = data.empresas || [];
                setEmpresas(list);
                setSelectedEmpresaId(data.current_empresa_id ?? list[0]?.id ?? null);
                setSelectedSucursalId(data.current_sucursal_id ?? null);
            } catch (error) {
                if (!cancelled) {
                    toast.error(error instanceof Error ? error.message : 'Error cargando empresas.');
                }
            } finally {
                if (!cancelled) setLoading(false);
            }
        };

        void loadOptions();

        return () => {
            cancelled = true;
        };
    }, [open, isSuperAdmin]);

    const filteredEmpresas = useMemo(() => {
        const term = search.trim().toLowerCase();
        if (!term) return empresas;
        return empresas.filter(
            (e) =>
                e.nombre.toLowerCase().includes(term) ||
                (e.razon_social || '').toLowerCase().includes(term) ||
                e.sucursales.some((s) => s.nombre.toLowerCase().includes(term)),
        );
    }, [empresas, search]);

    const selectedEmpresa = useMemo(
        () => empresas.find((e) => e.id === selectedEmpresaId) || null,
        [empresas, selectedEmpresaId],
    );

    const handleSelectEmpresa = (empresa: EmpresaOption) => {
        setSelectedEmpresaId(empresa.id);
        // Si la empresa tiene una sola sucursal, preseleccionarla; si tiene varias, dejar "Todas"
        if (empresa.sucursales.length === 1) {
            setSelectedSucursalId(empresa.sucursales[0].id);
        } else {
            setSelectedSucursalId(null);
        }
    };

    const handleApplySwitch = async () => {
        if (!selectedEmpresaId) return;
        setSubmitting(true);
        try {
            const res = await fetch('/admin/superadmin/tenant-switch', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify({
                    empresa_id: selectedEmpresaId,
                    sucursal_id: selectedSucursalId,
                }),
            });

            if (!res.ok) {
                const err = await res.json().catch(() => ({}));
                throw new Error(err.message || 'No se pudo cambiar de empresa.');
            }

            const data = await res.json();
            toast.success(
                `Contexto cambiado a ${data.empresa_nombre}${data.sucursal_nombre ? ` · ${data.sucursal_nombre}` : ' · Todas las sucursales'}`,
            );
            setOpen(false);
            window.location.reload();
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Error al cambiar contexto.');
        } finally {
            setSubmitting(false);
        }
    };

    const handleResetGlobal = async () => {
        setSubmitting(true);
        try {
            const res = await fetch('/admin/superadmin/tenant-switch/reset', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
            });

            if (!res.ok) {
                throw new Error('No se pudo volver al modo global.');
            }

            toast.success('Has vuelto al modo global de Super Administrador.');
            setOpen(false);
            window.location.reload();
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Error al restablecer contexto.');
        } finally {
            setSubmitting(false);
        }
    };

    const filteredBranchOptions = useMemo(() => {
        const term = branchSearch.trim().toLowerCase();
        if (!term) return availableSucursales;
        return availableSucursales.filter(
            (s) =>
                s.nombre.toLowerCase().includes(term) ||
                (s.direccion || '').toLowerCase().includes(term),
        );
    }, [availableSucursales, branchSearch]);

    const handleOpenBranchSwitch = () => {
        setActiveBranchId(ctx?.sucursal_id ?? null);
        setBranchSearch('');
        setBranchDialogOpen(true);
    };

    const handleApplyBranchSwitch = async () => {
        if (!isCompanyAdmin && activeBranchId === null) return;
        setSubmitting(true);
        try {
            const res = await fetch('/branch-switch', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify({
                    sucursal_id: activeBranchId,
                }),
            });

            if (!res.ok) {
                const err = await res.json().catch(() => ({}));
                throw new Error(err.message || 'No se pudo cambiar de sucursal.');
            }

            const data = await res.json();
            toast.success(
                `Sucursal activa: ${data.sucursal_nombre || 'Todas las sucursales'}`,
            );
            setBranchDialogOpen(false);
            window.location.reload();
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Error al cambiar de sucursal.');
        } finally {
            setSubmitting(false);
        }
    };

    if (!ctx) return null;

    const empresaLabel = ctx.empresa_nombre || 'Base Central';
    const sucursalLabel = ctx.sucursal_nombre || (isSwitched || isCompanyAdmin ? 'Todas las sucursales' : null);
    const isInteractive = isSuperAdmin || canSwitchBranch;

    const pillContent = (
        <div
            className={cn(
                'flex items-center gap-2 rounded-full border px-3 py-1 text-xs font-medium shadow-xs transition-colors select-none',
                isSwitched
                    ? 'border-amber-500/50 bg-amber-500/15 text-amber-900 hover:bg-amber-500/25 dark:text-amber-200'
                    : 'border-slate-200/80 bg-slate-50/90 text-slate-700 hover:bg-slate-100 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-200 dark:hover:bg-slate-800/80',
                isInteractive && 'cursor-pointer',
            )}
            title={
                isSuperAdmin
                    ? 'Haz clic para cambiar de empresa y sucursal'
                    : canSwitchBranch
                      ? 'Haz clic para cambiar de sucursal'
                      : `${empresaLabel}${sucursalLabel ? ` · ${sucursalLabel}` : ''}`
            }
        >
            <span className="relative flex size-2 shrink-0">
                <span
                    className={cn(
                        'absolute inline-flex h-full w-full animate-ping rounded-full opacity-75',
                        isSwitched ? 'bg-amber-400' : 'bg-emerald-400',
                    )}
                />
                <span
                    className={cn(
                        'relative inline-flex size-2 rounded-full',
                        isSwitched ? 'bg-amber-500' : 'bg-emerald-500',
                    )}
                />
            </span>
            <Building2
                className={cn(
                    'size-3.5 shrink-0',
                    isSwitched ? 'text-amber-600 dark:text-amber-400' : 'text-indigo-500 dark:text-indigo-400',
                )}
            />
            <span className="max-w-[130px] truncate font-semibold sm:max-w-[180px]">
                {empresaLabel}
            </span>
            {sucursalLabel && (
                <>
                    <span className={cn('text-muted-foreground/60', !canSwitchBranch && 'hidden md:inline')}>·</span>
                    <span className={cn('max-w-[130px] truncate text-muted-foreground', !canSwitchBranch && 'hidden md:inline')}>
                        {sucursalLabel}
                    </span>
                </>
            )}
            {isInteractive && (
                <ArrowLeftRight className="ml-0.5 size-3 shrink-0 opacity-70" />
            )}
        </div>
    );

    if (!isSuperAdmin && !canSwitchBranch) {
        return <div className="hidden sm:flex">{pillContent}</div>;
    }

    if (canSwitchBranch) {
        return (
            <>
                <button
                    type="button"
                    onClick={handleOpenBranchSwitch}
                    className="flex items-center focus:outline-none"
                    aria-label="Cambiar sucursal"
                >
                    {pillContent}
                </button>

                <Dialog open={branchDialogOpen} onOpenChange={setBranchDialogOpen}>
                    <DialogContent className="flex max-h-[90vh] w-full flex-col gap-0 overflow-hidden p-0 sm:max-w-lg">
                        <DialogHeader className="shrink-0 border-b px-6 pt-5 pb-4 pr-12 text-left">
                            <DialogTitle className="flex items-center gap-2.5 text-base font-semibold sm:text-lg">
                                <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                    <Store className="size-4" />
                                </span>
                                <span>Cambiar de Sucursal</span>
                            </DialogTitle>
                            <DialogDescription className="text-xs leading-relaxed sm:text-sm">
                                Selecciona la sucursal en la que deseas operar. Todo el sistema se adaptará a la sucursal elegida.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="min-w-0 flex-1 space-y-4 overflow-y-auto px-6 py-4">
                            <div className="flex min-w-0 items-center gap-2.5 rounded-xl border bg-muted/40 px-3.5 py-2.5 text-xs text-muted-foreground">
                                <span className="size-2 shrink-0 rounded-full bg-emerald-500" />
                                <span className="min-w-0 break-words">
                                    Sucursal activa actual:{' '}
                                    <strong className="text-foreground">
                                        {ctx.sucursal_nombre || 'Todas las sucursales'}
                                    </strong>
                                </span>
                            </div>

                            {availableSucursales.length > 5 && (
                                <div className="relative">
                                    <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                    <Input
                                        value={branchSearch}
                                        onChange={(e) => setBranchSearch(e.target.value)}
                                        placeholder="Buscar sucursal..."
                                        className="pl-9"
                                    />
                                </div>
                            )}

                            <div className="space-y-2.5">
                                {isCompanyAdmin && (
                                    <button
                                        type="button"
                                        onClick={() => setActiveBranchId(null)}
                                        className={cn(
                                            'flex w-full min-w-0 items-start justify-between gap-3 rounded-xl border p-3.5 text-left transition-all',
                                            activeBranchId === null
                                                ? 'border-primary bg-primary/10 ring-1 ring-primary/40'
                                                : 'border-border bg-card hover:bg-muted/50',
                                        )}
                                    >
                                        <div className="flex min-w-0 flex-1 items-start gap-3">
                                            <span
                                                className={cn(
                                                    'mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-lg border',
                                                    activeBranchId === null
                                                        ? 'border-primary/30 bg-primary/15 text-primary'
                                                        : 'border-border bg-muted/50 text-muted-foreground',
                                                )}
                                            >
                                                <Globe className="size-4" />
                                            </span>
                                            <div className="min-w-0 flex-1">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <p className="break-words text-sm font-semibold leading-snug text-foreground">
                                                        Todas las sucursales
                                                    </p>
                                                    {ctx.sucursal_id === null && (
                                                        <Badge variant="outline" className="text-[10px]">
                                                            Actual
                                                        </Badge>
                                                    )}
                                                </div>
                                                <p className="mt-0.5 break-words text-xs text-muted-foreground">
                                                    Ver toda la operación de {empresaLabel}
                                                </p>
                                            </div>
                                        </div>
                                        <span
                                            className={cn(
                                                'mt-1 flex size-5 shrink-0 items-center justify-center rounded-full border transition-colors',
                                                activeBranchId === null
                                                    ? 'border-primary bg-primary text-primary-foreground'
                                                    : 'border-muted-foreground/30 bg-background',
                                            )}
                                        >
                                            {activeBranchId === null && <Check className="size-3" />}
                                        </span>
                                    </button>
                                )}

                                {filteredBranchOptions.map((sucursal) => {
                                    const isSelected = activeBranchId === sucursal.id;
                                    const isCurrent = ctx.sucursal_id === sucursal.id;

                                    return (
                                        <button
                                            key={sucursal.id}
                                            type="button"
                                            onClick={() => setActiveBranchId(sucursal.id)}
                                            className={cn(
                                                'flex w-full min-w-0 items-start justify-between gap-3 rounded-xl border p-3.5 text-left transition-all',
                                                isSelected
                                                    ? 'border-primary bg-primary/10 ring-1 ring-primary/40'
                                                    : 'border-border bg-card hover:bg-muted/50',
                                            )}
                                        >
                                            <div className="flex min-w-0 flex-1 items-start gap-3">
                                                <span
                                                    className={cn(
                                                        'mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-lg border',
                                                        isSelected
                                                            ? 'border-primary/30 bg-primary/15 text-primary'
                                                            : 'border-border bg-muted/50 text-muted-foreground',
                                                    )}
                                                >
                                                    <Store className="size-4" />
                                                </span>
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <p className="break-words text-sm font-semibold leading-snug text-foreground">
                                                            {sucursal.nombre}
                                                        </p>
                                                        {sucursal.is_primary && (
                                                            <Badge variant="secondary" className="text-[10px]">
                                                                Principal
                                                            </Badge>
                                                        )}
                                                        {isCurrent && (
                                                            <Badge
                                                                variant="outline"
                                                                className="border-emerald-500/40 bg-emerald-500/10 text-[10px] text-emerald-600 dark:text-emerald-400"
                                                            >
                                                                Actual
                                                            </Badge>
                                                        )}
                                                    </div>
                                                    {sucursal.direccion && (
                                                        <p className="mt-1 flex items-start gap-1.5 text-xs text-muted-foreground">
                                                            <MapPin className="mt-0.5 size-3.5 shrink-0" />
                                                            <span className="line-clamp-2 break-words leading-snug">
                                                                {sucursal.direccion}
                                                            </span>
                                                        </p>
                                                    )}
                                                </div>
                                            </div>
                                            <span
                                                className={cn(
                                                    'mt-1 flex size-5 shrink-0 items-center justify-center rounded-full border transition-colors',
                                                    isSelected
                                                        ? 'border-primary bg-primary text-primary-foreground'
                                                        : 'border-muted-foreground/30 bg-background',
                                                )}
                                            >
                                                {isSelected && <Check className="size-3" />}
                                            </span>
                                        </button>
                                    );
                                })}
                            </div>
                        </div>

                        <DialogFooter className="shrink-0 border-t bg-muted/30 px-6 py-3.5">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setBranchDialogOpen(false)}
                                disabled={submitting}
                            >
                                Cancelar
                            </Button>
                            <Button
                                type="button"
                                disabled={
                                    submitting ||
                                    (!isCompanyAdmin && activeBranchId === null) ||
                                    activeBranchId === (ctx.sucursal_id ?? null)
                                }
                                onClick={handleApplyBranchSwitch}
                                className="gap-1.5"
                            >
                                {submitting ? (
                                    <Loader2 className="size-4 animate-spin" />
                                ) : (
                                    <ArrowLeftRight className="size-4" />
                                )}
                                Cambiar sucursal
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </>
        );
    }

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                className="flex items-center focus:outline-none"
                aria-label="Cambiar empresa y sucursal"
            >
                {pillContent}
            </button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-h-[90vh] max-w-2xl overflow-hidden p-0">
                    <DialogHeader className="border-b px-6 py-4">
                        <DialogTitle className="flex items-center gap-2">
                            <ArrowLeftRight className="size-5 text-primary" />
                            Cambiar Empresa y Sucursal
                        </DialogTitle>
                        <DialogDescription>
                            Selecciona la empresa y la sucursal en la que deseas operar como Super Administrador.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-4 px-6 py-4">
                        {/* Current Context Banner */}
                        <div
                            className={cn(
                                'flex flex-wrap items-center justify-between gap-2 rounded-xl border px-3.5 py-2.5 text-xs',
                                isSwitched
                                    ? 'border-amber-500/40 bg-amber-500/10 text-amber-900 dark:text-amber-200'
                                    : 'bg-muted/40 text-muted-foreground',
                            )}
                        >
                            <div className="flex items-center gap-2">
                                <Globe className="size-4 shrink-0" />
                                <span>
                                    Contexto actual:{' '}
                                    <strong className="text-foreground">
                                        {isSwitched
                                            ? `${empresaLabel} · ${sucursalLabel || 'Todas las sucursales'}`
                                            : `Modo Global (${empresaLabel})`}
                                    </strong>
                                </span>
                            </div>
                            {isSwitched && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="h-7 gap-1.5 text-xs"
                                    disabled={submitting}
                                    onClick={handleResetGlobal}
                                >
                                    <RotateCcw className="size-3" />
                                    Volver a modo global
                                </Button>
                            )}
                        </div>

                        {/* Search */}
                        <div className="relative">
                            <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Buscar empresa o sucursal..."
                                className="pl-9"
                            />
                        </div>

                        {loading ? (
                            <div className="flex items-center justify-center py-12 text-sm text-muted-foreground">
                                <Loader2 className="mr-2 size-5 animate-spin" />
                                Cargando empresas y sucursales...
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                {/* Empresas column */}
                                <div className="flex flex-col rounded-xl border">
                                    <div className="flex items-center justify-between border-b bg-muted/30 px-3 py-2 text-xs font-semibold text-muted-foreground uppercase">
                                        <span className="flex items-center gap-1.5">
                                            <Building2 className="size-3.5" />
                                            Empresas
                                        </span>
                                        <span>{filteredEmpresas.length}</span>
                                    </div>
                                    <div className="max-h-72 divide-y overflow-y-auto">
                                        {filteredEmpresas.length === 0 ? (
                                            <p className="px-4 py-8 text-center text-xs text-muted-foreground">
                                                No se encontraron empresas.
                                            </p>
                                        ) : (
                                            filteredEmpresas.map((empresa) => {
                                                const isSelected = selectedEmpresaId === empresa.id;
                                                return (
                                                    <button
                                                        key={empresa.id}
                                                        type="button"
                                                        onClick={() => handleSelectEmpresa(empresa)}
                                                        className={cn(
                                                            'flex w-full items-center justify-between gap-2 px-3 py-2.5 text-left transition-colors hover:bg-muted/50',
                                                            isSelected && 'bg-primary/10 text-primary',
                                                        )}
                                                    >
                                                        <div className="min-w-0">
                                                            <p className="truncate text-sm font-medium">
                                                                {empresa.nombre}
                                                            </p>
                                                            <p className="text-[11px] text-muted-foreground">
                                                                {empresa.sucursales.length}{' '}
                                                                {empresa.sucursales.length === 1
                                                                    ? 'sucursal'
                                                                    : 'sucursales'}
                                                            </p>
                                                        </div>
                                                        {isSelected && (
                                                            <Check className="size-4 shrink-0 text-primary" />
                                                        )}
                                                    </button>
                                                );
                                            })
                                        )}
                                    </div>
                                </div>

                                {/* Sucursales column */}
                                <div className="flex flex-col rounded-xl border">
                                    <div className="flex items-center justify-between border-b bg-muted/30 px-3 py-2 text-xs font-semibold text-muted-foreground uppercase">
                                        <span className="flex items-center gap-1.5">
                                            <Store className="size-3.5" />
                                            Sucursales
                                        </span>
                                        {selectedEmpresa && (
                                            <Badge variant="secondary" className="max-w-[130px] truncate text-[10px]">
                                                {selectedEmpresa.nombre}
                                            </Badge>
                                        )}
                                    </div>
                                    <div className="max-h-72 divide-y overflow-y-auto">
                                        {!selectedEmpresa ? (
                                            <p className="px-4 py-8 text-center text-xs text-muted-foreground">
                                                Selecciona una empresa para ver sus sucursales.
                                            </p>
                                        ) : (
                                            <>
                                                {/* Option: All branches */}
                                                <button
                                                    type="button"
                                                    onClick={() => setSelectedSucursalId(null)}
                                                    className={cn(
                                                        'flex w-full items-center justify-between gap-2 px-3 py-2.5 text-left transition-colors hover:bg-muted/50',
                                                        selectedSucursalId === null && 'bg-primary/10 text-primary',
                                                    )}
                                                >
                                                    <div className="min-w-0">
                                                        <p className="text-sm font-medium">
                                                            Todas las sucursales
                                                        </p>
                                                        <p className="text-[11px] text-muted-foreground">
                                                            Ver toda la operación de {selectedEmpresa.nombre}
                                                        </p>
                                                    </div>
                                                    {selectedSucursalId === null && (
                                                        <Check className="size-4 shrink-0 text-primary" />
                                                    )}
                                                </button>

                                                {selectedEmpresa.sucursales.map((sucursal) => {
                                                    const isSelected = selectedSucursalId === sucursal.id;
                                                    return (
                                                        <button
                                                            key={sucursal.id}
                                                            type="button"
                                                            onClick={() => setSelectedSucursalId(sucursal.id)}
                                                            className={cn(
                                                                'flex w-full items-center justify-between gap-2 px-3 py-2.5 text-left transition-colors hover:bg-muted/50',
                                                                isSelected && 'bg-primary/10 text-primary',
                                                            )}
                                                        >
                                                            <div className="min-w-0">
                                                                <p className="truncate text-sm font-medium">
                                                                    {sucursal.nombre}
                                                                </p>
                                                                {sucursal.direccion && (
                                                                    <p className="flex items-center gap-1 truncate text-[11px] text-muted-foreground">
                                                                        <MapPin className="size-3 shrink-0" />
                                                                        {sucursal.direccion}
                                                                    </p>
                                                                )}
                                                            </div>
                                                            {isSelected && (
                                                                <Check className="size-4 shrink-0 text-primary" />
                                                            )}
                                                        </button>
                                                    );
                                                })}
                                            </>
                                        )}
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>

                    <DialogFooter className="border-t bg-muted/20 px-6 py-3">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setOpen(false)}
                            disabled={submitting}
                        >
                            Cancelar
                        </Button>
                        <Button
                            type="button"
                            disabled={submitting || !selectedEmpresaId}
                            onClick={handleApplySwitch}
                            className="gap-1.5"
                        >
                            {submitting ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <ArrowLeftRight className="size-4" />
                            )}
                            Cambiar contexto
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
