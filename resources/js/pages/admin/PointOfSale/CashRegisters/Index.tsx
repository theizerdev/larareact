import { Head, useForm, router, usePage } from '@inertiajs/react';
import { Wallet, Plus, CheckCircle, XCircle, MoreVertical, Eye, Lock, RefreshCw, Landmark, Info } from 'lucide-react';
import React, { useState } from 'react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import type { ColumnDef } from '@/components/data-table';
import { DataTable } from '@/components/data-table';
import { FilterBar, FilterField } from '@/components/filter-bar';
import { ModuleHeader } from '@/components/module-header';
import { StatCard } from '@/components/stat-card';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogFooter,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useTranslate } from '@/hooks/use-translate';
import { cleanParams, cn } from '@/lib/utils';
import type { Paginated } from '@/types/app';
import { notifySuccess, notifyError } from '@/utils/notifications';

interface User {
    id: number;
    name: string;
    email: string;
}

interface CashRegister {
    id: number;
    user_id: number;
    user: User;
    opening_amount: number;
    closing_amount: number | null;
    opened_at: string;
    closed_at: string | null;
    status: 'open' | 'closed';
    movements_count?: number;
}

interface Props {
    cajas: Paginated<CashRegister>;
    activeRegister?: CashRegister | null;
    currencySymbol?: string;
    filters: {
        search?: string;
        status?: string;
        perPage?: string;
    };
}

export default function Index({ cajas, activeRegister, currencySymbol = '$', filters }: Props) {
    const { __ } = useTranslate();
    const pageProps = usePage().props as any;
    const isVenezuela = Boolean(pageProps?.isVenezuela);
    const currencyCode = pageProps?.currencyCode || 'MXN';

    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [isSyncingBcv, setIsSyncingBcv] = useState(false);
    const [cajaToClose, setCajaToClose] = useState<CashRegister | null>(null);
    const [isCloseOpen, setIsCloseOpen] = useState(false);
    const [countedAmount, setCountedAmount] = useState<string>('');
    const [closingProcess, setClosingProcess] = useState(false);

    // Filtros
    const [searchTerm, setSearchTerm] = useState(filters.search || '');
    const [statusFilter, setStatusFilter] = useState(filters.status || '');
    const [perPageFilter, setPerPageFilter] = useState(filters.perPage || '10');

    React.useEffect(() => {
        const timer = setTimeout(() => {
            router.get(
                window.location.pathname,
                cleanParams({ search: searchTerm, status: statusFilter, perPage: perPageFilter }),
                { preserveState: true, preserveScroll: true }
            );
        }, 300);

        return () => clearTimeout(timer);
    }, [searchTerm, statusFilter, perPageFilter]);

    const breadcrumbs = [
        { title: __('Dashboard'), href: '/admin/dashboard' },
        { title: __('Punto de Venta'), href: '#' },
        { title: __('Flujo de Caja'), href: '/admin/cajas' },
    ];

    const { data, setData, post, processing, errors, reset } = useForm({
        opening_amount: '',
        valor_dolar: '',
    });

    const handleSyncBcv = async () => {
        setIsSyncingBcv(true);
        try {
            const res = await fetch('/admin/cajas/bcv-rate', {
                headers: {
                    'Accept': 'application/json',
                },
            });
            const result = await res.json();
            if (res.ok && result.success && result.rate) {
                setData('valor_dolar', String(result.rate));
                notifySuccess(`${__('Tasa del BCV obtenida exitosamente:')} ${result.rate} Bs.`);
            } else {
                notifyError(result.message || __('No se pudo obtener la tasa del BCV.'));
            }
        } catch (error) {
            notifyError(__('Error de conexión al consultar la tasa del BCV.'));
        } finally {
            setIsSyncingBcv(false);
        }
    };

    const handleOpenCreate = () => {
        reset();
        setIsCreateOpen(true);
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        post('/admin/cajas', {
            onSuccess: () => {
                setIsCreateOpen(false);
                reset();
                notifySuccess(__('Caja aperturada exitosamente.'));
            },
            onError: () => notifyError(__('Ocurrió un error al abrir la caja.')),
        });
    };

    const handleOpenCloseModal = (caja: CashRegister) => {
        setCajaToClose(caja);
        setCountedAmount('');
        setIsCloseOpen(true);
    };

    const handleConfirmClose = (e: React.FormEvent) => {
        e.preventDefault();
        if (!cajaToClose) return;
        setClosingProcess(true);
        router.post(`/admin/cajas/${cajaToClose.id}/close`,
            { counted_amount: countedAmount !== '' ? parseFloat(countedAmount) : null },
            {
                onSuccess: () => {
                    setIsCloseOpen(false);
                    setCajaToClose(null);
                    setClosingProcess(false);
                    notifySuccess(__('Caja cerrada exitosamente.'));
                },
                onError: () => {
                    setClosingProcess(false);
                    notifyError(__('Ocurrió un error al cerrar la caja.'));
                },
            }
        );
    };

    const columns: ColumnDef<CashRegister>[] = [
        {
            header: __('Cajero / Usuario'),
            accessorKey: 'user.name' as any,
            className: 'font-medium',
            cell: (caja) => (
                <div className="flex items-center gap-3">
                    <div className="w-8 h-8 rounded bg-blue-100 dark:bg-blue-900/30 flex items-center justify-center">
                        <Wallet className="w-4 h-4 text-blue-600 dark:text-blue-400" />
                    </div>
                    <div>
                        <p className="font-medium text-sm">{caja.user?.name || `Usuario #${caja.user_id}`}</p>
                        <p className="text-xs text-muted-foreground">{caja.user?.email}</p>
                    </div>
                </div>
            ),
        },
        {
            header: __('Monto Inicial'),
            accessorKey: 'opening_amount',
            cell: (caja) => (
                <span className="font-mono font-medium">
                    {currencySymbol}{Number(caja.opening_amount || 0).toFixed(2)}
                </span>
            ),
        },
        {
            header: __('Monto Final'),
            accessorKey: 'closing_amount',
            cell: (caja) => (
                <span className="font-mono font-medium">
                    {caja.closing_amount !== null && caja.closing_amount !== undefined
                        ? `${currencySymbol}${Number(caja.closing_amount).toFixed(2)}`
                        : '-'}
                </span>
            ),
        },
        {
            header: __('Estado'),
            stopRowClick: true,
            cell: (caja) => (
                <span className={cn(
                    'text-xs font-medium px-2.5 py-0.5 rounded-full border',
                    caja.status === 'open'
                        ? 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950/20 dark:text-emerald-400 dark:border-emerald-900'
                        : 'bg-slate-50 text-slate-600 border-slate-200 dark:bg-slate-900/20 dark:text-slate-400 dark:border-slate-800'
                )}>
                    {caja.status === 'open' ? __('Abierta') : __('Cerrada')}
                </span>
            ),
        },
        {
            header: __('Apertura'),
            accessorKey: 'opened_at',
            cell: (caja) => (
                <span className="text-xs text-muted-foreground">
                    {caja.opened_at ? new Date(caja.opened_at).toLocaleString() : '-'}
                </span>
            ),
        },
        {
            header: __('Cierre'),
            accessorKey: 'closed_at',
            cell: (caja) => (
                <span className="text-xs text-muted-foreground">
                    {caja.closed_at ? new Date(caja.closed_at).toLocaleString() : '-'}
                </span>
            ),
        },
        {
            header: __('Acciones'),
            className: 'text-right',
            cell: (caja) => {
                const currentUserId = pageProps.auth?.user?.id;
                const userRoles: any[] = Array.isArray(pageProps.auth?.user?.roles) ? pageProps.auth.user.roles : [];
                const isAdmin = Boolean(
                    pageProps.auth?.user?.is_super_admin ||
                    pageProps.auth?.user?.is_admin ||
                    currentUserId === 1 ||
                    userRoles.some((r: any) => {
                        const name = typeof r === 'string' ? r : r?.name;
                        return name && ['administrador', 'admin', 'super administrador', 'super-admin'].includes(name.toLowerCase());
                    })
                );
                const canClose = currentUserId === caja.user_id || isAdmin;

                return (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button variant="ghost" size="icon">
                                <MoreVertical className="h-4 w-4" />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuItem onClick={() => router.get(`/admin/cajas/${caja.id}`)}>
                                <Eye className="mr-2 h-4 w-4" />
                                {__('Ver Detalle')}
                            </DropdownMenuItem>
                            {caja.status === 'open' && (
                                canClose ? (
                                    <DropdownMenuItem
                                        onClick={() => handleOpenCloseModal(caja)}
                                        className="text-rose-500 hover:text-rose-700 font-medium"
                                    >
                                        <Lock className="mr-2 h-4 w-4" />
                                        {__('Cerrar Caja')}
                                    </DropdownMenuItem>
                                ) : (
                                    <DropdownMenuItem
                                        disabled
                                        className="text-muted-foreground opacity-60 text-xs cursor-not-allowed"
                                        title={__('Solo el usuario que aperturó esta caja puede realizar el cierre')}
                                    >
                                        <Lock className="mr-2 h-3.5 w-3.5 text-slate-400" />
                                        {__('Solo')} {caja.user?.name ? caja.user.name.split(' ')[0] : __('aperturador')} {__('puede cerrar')}
                                    </DropdownMenuItem>
                                )
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>
                );
            },
        },
    ];

    const totalCount = (cajas as any)?.meta?.total ?? cajas.total ?? cajas.data.length;
    const openCount = cajas.data.filter((c) => c.status === 'open').length;
    const closedCount = cajas.data.filter((c) => c.status === 'closed').length;

    return (
        <>
            <Head title={__('Flujo de Caja - Apertura y Cierre')} />

            <div className="space-y-6">
                <Breadcrumbs breadcrumbs={breadcrumbs} />

                <ModuleHeader
                    icon={<Wallet className="h-6 w-6 text-white" />}
                    title={__('Flujo de Caja')}
                    description={__('Gestión de aperturas, cierres y movimientos de dinero en caja.')}
                    colorClassName="bg-blue-600"
                >
                    {activeRegister ? (
                        <Button
                            variant="default"
                            className="bg-emerald-600 hover:bg-emerald-700 text-white"
                            onClick={() => router.get(`/admin/cajas/${activeRegister.id}`)}
                        >
                            <Eye className="mr-2 h-4 w-4" />
                            {__('Ir a mi Caja Abierta')} ({currencySymbol}{Number(activeRegister.opening_amount || 0).toFixed(2)})
                        </Button>
                    ) : (
                        <Button onClick={handleOpenCreate}>
                            <Plus className="mr-2 h-4 w-4" />
                            {__('Aperturar Caja')}
                        </Button>
                    )}
                </ModuleHeader>

                {/* Stat Cards */}
                <div className="grid grid-cols-1 gap-6 md:grid-cols-3">
                    <StatCard
                        icon={<Wallet className="h-6 w-6" />}
                        title={__('TOTAL REGISTROS DE CAJA')}
                        value={totalCount}
                        colorClassName="bg-blue-100 text-blue-600"
                    />
                    <StatCard
                        icon={<CheckCircle className="h-6 w-6" />}
                        title={__('CAJAS ABIERTAS')}
                        value={openCount}
                        colorClassName="bg-emerald-100 text-emerald-600"
                    />
                    <StatCard
                        icon={<XCircle className="h-6 w-6" />}
                        title={__('CAJAS CERRADAS')}
                        value={closedCount}
                        colorClassName="bg-slate-100 text-slate-600"
                    />
                </div>

                {/* Filtros */}
                <FilterBar>
                    <div className="flex flex-wrap items-end gap-4">
                        <FilterField label={__('Buscar por Cajero')}>
                            <Input
                                placeholder={__('Buscar usuario...')}
                                className="w-full md:w-80"
                                value={searchTerm}
                                onChange={(e) => setSearchTerm(e.target.value)}
                            />
                        </FilterField>
                        <FilterField label={__('Estado')}>
                            <Select value={statusFilter} onValueChange={setStatusFilter}>
                                <SelectTrigger className="w-full md:w-44">
                                    <SelectValue placeholder={__('Todos')} />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="">{__('Todos')}</SelectItem>
                                    <SelectItem value="open">{__('Abiertas')}</SelectItem>
                                    <SelectItem value="closed">{__('Cerradas')}</SelectItem>
                                </SelectContent>
                            </Select>
                        </FilterField>
                        <FilterField label={__('Registros por página')}>
                            <Select value={perPageFilter} onValueChange={setPerPageFilter}>
                                <SelectTrigger className="w-full md:w-36">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="10">10</SelectItem>
                                    <SelectItem value="25">25</SelectItem>
                                    <SelectItem value="50">50</SelectItem>
                                    <SelectItem value="100">100</SelectItem>
                                </SelectContent>
                            </Select>
                        </FilterField>
                    </div>
                </FilterBar>

                <DataTable
                    columns={columns}
                    data={cajas}
                />

                {/* Dialog Modal Aperturar Caja */}
                <Dialog open={isCreateOpen} onOpenChange={setIsCreateOpen}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{__('Aperturar Caja')}</DialogTitle>
                            <DialogDescription>
                                {__('Ingrese el monto inicial en efectivo para iniciar la sesión de caja.')}
                            </DialogDescription>
                        </DialogHeader>

                        <form onSubmit={handleSubmit} className="space-y-4 py-2">
                            <div className="space-y-2">
                                <Label htmlFor="opening_amount">{__('Monto Inicial')} ({currencySymbol})</Label>
                                <Input
                                    id="opening_amount"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={data.opening_amount}
                                    onChange={(e) => setData('opening_amount', e.target.value)}
                                    placeholder="Ej: 100.00"
                                    required
                                />
                                {errors.opening_amount && (
                                    <p className="text-xs text-rose-500">{errors.opening_amount}</p>
                                )}
                            </div>

                            <div className="space-y-2">
                                <div className="flex items-center justify-between gap-2">
                                    <Label htmlFor="valor_dolar" className="font-semibold flex items-center gap-1.5 text-xs">
                                        <span>{__('Valor del Dólar')} ($1 USD = {currencySymbol} {currencyCode})</span>
                                    </Label>
                                    {isVenezuela && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={handleSyncBcv}
                                            disabled={isSyncingBcv}
                                            className="h-7 px-2.5 text-[11px] font-extrabold gap-1 text-emerald-700 bg-emerald-50 border-emerald-300 hover:bg-emerald-100 dark:bg-emerald-950/60 dark:text-emerald-300 dark:border-emerald-800 shrink-0"
                                        >
                                            <RefreshCw className={`w-3 h-3 ${isSyncingBcv ? 'animate-spin' : ''}`} />
                                            {isSyncingBcv ? __('Obteniendo...') : __('Sincronizar BCV')}
                                        </Button>
                                    )}
                                </div>
                                <Input
                                    id="valor_dolar"
                                    type="number"
                                    step="0.0001"
                                    min="0.01"
                                    value={data.valor_dolar}
                                    onChange={(e) => setData('valor_dolar', e.target.value)}
                                    placeholder="Ej: 20.00"
                                    required
                                />
                                {isVenezuela && (
                                    <div className="space-y-1 mt-1">
                                        <p className="text-[11px] text-muted-foreground flex items-center gap-1">
                                            <Landmark className="w-3.5 h-3.5 text-emerald-600 shrink-0" />
                                            <span>{__('Obtiene directamente la tasa oficial publicada por el Banco Central de Venezuela (BCV).')}</span>
                                        </p>
                                        {Number(data.valor_dolar) > 0 && (
                                            <div className="p-2.5 bg-emerald-500/10 border border-emerald-500/20 rounded-lg text-xs font-mono">
                                                <p className="text-[11px] text-emerald-700 dark:text-emerald-300 font-semibold mb-0.5">
                                                    {__('Fórmula de Conversión (USD ↔ Bs.):')}
                                                </p>
                                                <p className="font-bold text-emerald-600 dark:text-emerald-400">
                                                    $580.00 USD × {Number(data.valor_dolar).toFixed(2)} = Bs. {(580 * Number(data.valor_dolar)).toLocaleString('es-VE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                                                </p>
                                            </div>
                                        )}
                                    </div>
                                )}
                                {errors.valor_dolar && (
                                    <p className="text-xs text-rose-500">{errors.valor_dolar}</p>
                                )}
                            </div>

                            <DialogFooter>
                                <Button type="button" variant="outline" onClick={() => setIsCreateOpen(false)}>
                                    {__('Cancelar')}
                                </Button>
                                <Button type="submit" disabled={processing}>
                                    {__('Abrir Caja')}
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>

                {/* Modal de Cierre de Caja */}
                <Dialog open={isCloseOpen} onOpenChange={setIsCloseOpen}>
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2 text-rose-600 dark:text-rose-400">
                                <Lock className="w-5 h-5" />
                                {__('Cerrar Caja')} #{cajaToClose?.id}
                            </DialogTitle>
                            <DialogDescription>
                                {__('El sistema calculará automáticamente el arqueo neto deduciendo cualquier venta anulada.')}
                            </DialogDescription>
                        </DialogHeader>

                        {cajaToClose && (
                            <form onSubmit={handleConfirmClose} className="space-y-4 py-2">
                                <div className="p-3 bg-slate-50 dark:bg-slate-900 rounded-lg border border-slate-200 dark:border-slate-800 space-y-1.5 text-xs">
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{__('Cajero')}:</span>
                                        <span className="font-semibold">{cajaToClose.user?.name || `Usuario #${cajaToClose.user_id}`}</span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">{__('Apertura Inicial')}:</span>
                                        <span className="font-mono font-bold text-blue-600 dark:text-blue-400">
                                            {currencySymbol}{Number(cajaToClose.opening_amount || 0).toFixed(2)}
                                        </span>
                                    </div>
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="counted_amount" className="font-semibold text-sm">
                                        {__('Efectivo Contado en Caja')} ({currencySymbol})
                                    </Label>
                                    <Input
                                        id="counted_amount"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value={countedAmount}
                                        onChange={(e) => setCountedAmount(e.target.value)}
                                        placeholder={__('Opcional: Si lo deja vacío se usará el saldo esperado')}
                                        className="font-mono"
                                    />
                                    <p className="text-[11px] text-muted-foreground">
                                        {__('Si no ingresa un monto físico, el sistema cerrará la caja con el saldo neto calculado.')}
                                    </p>
                                </div>

                                <div className="p-2.5 bg-blue-50 dark:bg-blue-950/30 border border-blue-200 dark:border-blue-900/50 rounded-lg flex items-start gap-2 text-xs text-blue-700 dark:text-blue-300">
                                    <Info className="w-4 h-4 shrink-0 mt-0.5" />
                                    <span>
                                        {__('Las ventas anuladas han sido deducidas de los ingresos y del saldo en efectivo de la caja.')}
                                    </span>
                                </div>

                                <DialogFooter>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setIsCloseOpen(false)}
                                        disabled={closingProcess}
                                    >
                                        {__('Cancelar')}
                                    </Button>
                                    <Button
                                        type="submit"
                                        variant="destructive"
                                        disabled={closingProcess}
                                    >
                                        {closingProcess ? __('Cerrando...') : __('Confirmar Cierre')}
                                    </Button>
                                </DialogFooter>
                            </form>
                        )}
                    </DialogContent>
                </Dialog>
            </div>
        </>
    );
}
