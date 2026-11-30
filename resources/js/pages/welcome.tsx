import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Zap,
    Smartphone,
    ShieldCheck,
    Coins,
    Package,
    Wallet,
    CheckCircle2,
    ArrowRight,
    ChevronRight,
    Sparkles,
    Laptop,
    ChevronDown,
    Check,
    Lock,
    Send,
    MessageSquare,
    Building2,
    User,
    Phone,
    Mail,
    Clock,
    Loader2,
    Star,
    Quote,
    TrendingUp,
    FileSpreadsheet,
    Calculator,
    Scale,
    BookOpen,
    Wrench,
    QrCode,
    Database,
    Activity,
    Shield,
    ShoppingCart,
    Trash2,
    Bell,
    Camera,
    ClipboardCheck,
    CreditCard,
    Percent,
    Printer,
    Tag,
    Workflow,
    Layers,
    Bot,
    Menu,
    X,
    Receipt,
    Users,
} from 'lucide-react';
import React, { useEffect, useState } from 'react';
import { useTranslate } from '@/hooks/use-translate';
import BackgroundParticles from '@/components/background-particles';
import PagePreloader from '@/components/page-preloader';

export default function Welcome() {
    const pageProps = usePage().props as any;
    const auth = pageProps.auth || {};
    const { __ } = useTranslate();

    const [cartPlan, setCartPlan] = useState<any>(() => {
        if (typeof window === 'undefined') return null;
        try {
            const raw = window.localStorage.getItem('fixsale_cart_plan');
            return raw ? JSON.parse(raw) : null;
        } catch {
            return null;
        }
    });
    const [cartOpen, setCartOpen] = useState(false);

    useEffect(() => {
        try {
            if (cartPlan) {
                window.localStorage.setItem('fixsale_cart_plan', JSON.stringify(cartPlan));
            } else {
                window.localStorage.removeItem('fixsale_cart_plan');
            }
        } catch {
            // ignore storage errors
        }
    }, [cartPlan]);

    const handleSelectPlanToCart = (plan: any) => {
        const isFree = Number(plan.ciclo_meses) === 0 || (plan.nombre || '').toLowerCase().includes('prueba');
        const isAnnual = Number(plan.ciclo_meses) === 12;
        const price = isFree
            ? 0
            : isAnnual
                ? (Number(plan.precio_12_meses) > 0 ? Number(plan.precio_12_meses) : 1000)
                : Number(plan.precio_promocional_mensual || plan.precio_regular_mensual || 149);

        setCartPlan({
            id: plan.id,
            nombre: plan.nombre,
            ciclo_meses: Number(plan.ciclo_meses ?? (isAnnual ? 12 : isFree ? 0 : 1)),
            precio: price,
            descripcion: plan.descripcion || '',
        });
        setCartOpen(true);
    };

    // Detección dinámica de país (Venezuela vs Internacional)
    const isVenezuela = Boolean(pageProps.isVenezuela);
    const countryCode = pageProps.countryCode || 'MX';
    const currencySymbol = pageProps.currencySymbol || '$';
    const currencyCode = pageProps.currencyCode || 'MXN';

    const countryOptions = [
        { code: 'VE', name: 'Venezuela', dialCode: '+58', flag: '🇻🇪' },
        { code: 'MX', name: 'México', dialCode: '+52', flag: '🇲🇽' },
        { code: 'CL', name: 'Chile', dialCode: '+56', flag: '🇨🇱' },
        { code: 'CO', name: 'Colombia', dialCode: '+57', flag: '🇨🇴' },
        { code: 'AR', name: 'Argentina', dialCode: '+54', flag: '🇦🇷' },
        { code: 'PE', name: 'Perú', dialCode: '+51', flag: '🇵🇪' },
        { code: 'ES', name: 'España', dialCode: '+34', flag: '🇪🇸' },
        { code: 'US', name: 'Estados Unidos', dialCode: '+1', flag: '🇺🇸' },
        { code: 'EC', name: 'Ecuador', dialCode: '+593', flag: '🇪🇨' },
        { code: 'PA', name: 'Panamá', dialCode: '+507', flag: '🇵🇦' },
        { code: 'DO', name: 'Rep. Dominicana', dialCode: '+1-809', flag: '🇩🇴' },
    ];

    const defaultDial = isVenezuela ? '+58' : (countryOptions.find(c => c.code === countryCode)?.dialCode || '+52');

    const [activeFaq, setActiveFaq] = useState<number | null>(0);
    const [heroTab, setHeroTab] = useState<'pos' | 'cobro' | 'dashboard'>('pos');
    const [posPreview, setPosPreview] = useState<'terminal' | 'cobro'>('terminal');
    const [notifTab, setNotifTab] = useState<'whatsapp_status' | 'portal_approval' | 'stock_alert' | 'welcome_otp'>('whatsapp_status');
    const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
    const [contactForm, setContactForm] = useState({
        name: '',
        business: '',
        countryDial: defaultDial,
        phone: '',
        message: '',
    });

    const [isSubmitting, setIsSubmitting] = useState(false);
    const [submitFeedback, setSubmitFeedback] = useState<{ type: 'success' | 'error'; message: string } | null>(null);

    const toggleFaq = (index: number) => {
        setActiveFaq(activeFaq === index ? null : index);
    };

    const handleContactSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (isSubmitting) return;

        setIsSubmitting(true);
        setSubmitFeedback(null);

        try {
            const csrfToken = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';
            const res = await fetch('/contact-request', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    name: contactForm.name,
                    business: contactForm.business,
                    country_dial: contactForm.countryDial,
                    phone: contactForm.phone,
                    message: contactForm.message,
                }),
            });

            const data = await res.json();

            if (res.ok && data?.success) {
                setSubmitFeedback({
                    type: 'success',
                    message: data.message || __('¡Gracias por contactarnos! Tu mensaje ha sido enviado exitosamente.'),
                });
                setContactForm({
                    name: '',
                    business: '',
                    countryDial: defaultDial,
                    phone: '',
                    message: '',
                });
            } else {
                setSubmitFeedback({
                    type: 'error',
                    message: data?.message || __('Ocurrió un problema al enviar tu mensaje. Por favor intenta de nuevo.'),
                });
            }
        } catch (err: any) {
            setSubmitFeedback({
                type: 'error',
                message: __('Ocurrió un problema al enviar tu mensaje. Por favor intenta de nuevo.'),
            });
        } finally {
            setIsSubmitting(false);
        }
    };

    return (
        <>
            <Head>
                <title>{__('FixSale | Punto de Venta, Inventario y Automatización WhatsApp')}</title>
                <meta name="description" content={__('Plataforma integral de Punto de Venta (POS), Control de Inventario, Gestión de Servicio Técnico y Automatización por WhatsApp. Potencia la gestión y ventas de tu empresa.')} />
                <meta name="keywords" content="FixSale, SERVITEC, punto de venta, pos, inventario, servicio tecnico, taller, whatsapp automatizacion, facturacion, gestion comercial" />
                <meta property="og:title" content={__('FixSale | Punto de Venta, Inventario y Automatización WhatsApp')} />
                <meta property="og:description" content={__('Plataforma integral de Punto de Venta (POS), Control de Inventario, Gestión de Servicio Técnico y Automatización por WhatsApp.')} />
                <meta property="og:type" content="website" />
                <meta property="og:image" content="/image/logo/2.png" />
                <meta name="twitter:card" content="summary_large_image" />
                <meta name="twitter:title" content={__('FixSale | Punto de Venta, Inventario y Automatización WhatsApp')} />
                <meta name="twitter:description" content={__('Plataforma integral de Punto de Venta (POS), Control de Inventario, Gestión de Servicio Técnico y Automatización por WhatsApp.')} />
                <meta name="twitter:image" content="/image/logo/2.png" />
            </Head>

            {/* ─── PRELOADER CON ISOTIPO MINI FIXSALE (2.PNG) ────────────────────────── */}
            <PagePreloader logoPath="/image/logo/2.png" durationMs={1100} slogan={__('Controla. Vende. Crece.')} />

            <div className="relative min-h-screen bg-slate-50 text-slate-800 font-sans selection:bg-orange-500 selection:text-white antialiased overflow-x-hidden pt-20">
                {/* ─── CANVASES & PARTICLES DECORATION ──────────────────────────────────── */}
                <BackgroundParticles particleCount={40} colorScheme="brand" />

                {/* ─── SOFT BACKGROUND DECORATIONS (LIGHT MODE) ────────────────────────────── */}
                <div className="fixed top-0 left-1/2 -translate-x-1/2 w-full max-w-7xl h-[500px] bg-gradient-to-b from-orange-500/5 via-blue-500/5 to-transparent blur-3xl pointer-events-none -z-10" />
                <div className="fixed top-1/3 left-0 w-96 h-96 bg-blue-600/5 blur-[120px] pointer-events-none -z-10" />
                <div className="fixed bottom-10 right-0 w-96 h-96 bg-orange-500/5 blur-[120px] pointer-events-none -z-10" />

                {/* ─── HEADER / NAVBAR SIEMPRE VISIBLE ────────────────────────────────────── */}
                <header className="fixed top-0 left-0 right-0 z-50 backdrop-blur-xl bg-white/95 border-b border-slate-200/80 shadow-sm transition-all">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-20 flex items-center justify-between gap-4">
                        {/* Logo Horizontal Completo FixSale (Light Mode) */}
                        <Link href="/" className="flex items-center gap-3 group">
                            <img
                                src="/image/logo/5.png"
                                alt="FixSale Logo"
                                className="h-12 sm:h-14 w-auto object-contain transition-transform group-hover:scale-105"
                            />
                        </Link>

                        {/* Menú Nav Desktop */}
                        <nav className="hidden lg:flex items-center gap-7 text-sm font-semibold text-slate-600">
                            <a href="#pos-showcase" className="hover:text-[#ff5a00] transition-colors">
                                {__('Punto de Venta')}
                            </a>
                            <a href="#recepcion" className="hover:text-[#ff5a00] transition-colors">
                                {__('Recepción & Taller')}
                            </a>
                            <a href="#automatizacion" className="hover:text-[#ff5a00] transition-colors">
                                {__('Automatización')}
                            </a>
                            <a href="#features" className="hover:text-[#ff5a00] transition-colors">
                                {__('Módulos')}
                            </a>
                            <a href="#pricing" className="hover:text-[#ff5a00] transition-colors">
                                {__('Planes')}
                            </a>
                            <a href="#contact" className="hover:text-[#ff5a00] transition-colors">
                                {__('Contacto')}
                            </a>
                        </nav>

                        {/* Acciones de Auth + Carrito */}
                        <div className="flex items-center gap-3 relative">
                            {!auth.user && (
                                <div className="relative">
                                    <button
                                        type="button"
                                        onClick={() => setCartOpen((prev) => !prev)}
                                        className="relative inline-flex items-center justify-center w-10 h-10 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 transition-colors shadow-sm"
                                        title={__('Carrito de compra')}
                                    >
                                        <ShoppingCart className="w-4 h-4" />
                                        {cartPlan && (
                                            <span className="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full bg-[#ff5a00] text-white text-[10px] font-black flex items-center justify-center shadow">
                                                1
                                            </span>
                                        )}
                                    </button>

                                    {cartOpen && (
                                        <div className="absolute right-0 mt-2 w-[calc(100vw-2rem)] max-w-xs sm:w-72 rounded-2xl bg-white border border-slate-200 shadow-2xl p-4 z-50 space-y-3">
                                            <div className="flex items-center justify-between border-b border-slate-100 pb-2">
                                                <span className="text-xs font-extrabold uppercase tracking-wider text-[#08264e]">
                                                    {__('Tu Carrito')}
                                                </span>
                                                {cartPlan && (
                                                    <button
                                                        type="button"
                                                        onClick={() => setCartPlan(null)}
                                                        className="text-[11px] text-rose-500 hover:text-rose-600 inline-flex items-center gap-1 font-semibold"
                                                    >
                                                        <Trash2 className="w-3 h-3" />
                                                        {__('Vaciar')}
                                                    </button>
                                                )}
                                            </div>
                                            {cartPlan ? (
                                                <div className="space-y-3">
                                                    <div className="rounded-xl bg-slate-50 border border-slate-100 p-3">
                                                        <p className="text-sm font-black text-[#08264e]">{cartPlan.nombre}</p>
                                                        <p className="text-xs font-bold text-[#ff5a00] mt-0.5">
                                                            {cartPlan.precio === 0
                                                                ? '$0 MXN (7 días gratis)'
                                                                : `$${Number(cartPlan.precio).toLocaleString('es-MX')} MXN / ${cartPlan.ciclo_meses === 12 ? 'año' : 'mes'}`}
                                                        </p>
                                                    </div>
                                                    <Link
                                                        href={`/register?plan_id=${cartPlan.id}`}
                                                        onClick={() => setCartOpen(false)}
                                                        className="w-full py-2.5 px-4 rounded-xl bg-gradient-to-r from-[#ff5a00] to-orange-600 text-white text-xs font-extrabold text-center inline-flex items-center justify-center gap-1.5 shadow-md"
                                                    >
                                                        {__('Ir al Checkout')}
                                                        <ArrowRight className="w-3.5 h-3.5" />
                                                    </Link>
                                                </div>
                                            ) : (
                                                <div className="text-center py-3 space-y-2">
                                                    <p className="text-xs text-slate-500">
                                                        {__('Tu carrito está vacío. Selecciona un plan para comenzar.')}
                                                    </p>
                                                    <a
                                                        href="#pricing"
                                                        onClick={() => setCartOpen(false)}
                                                        className="inline-block text-xs font-bold text-[#ff5a00] hover:underline"
                                                    >
                                                        {__('Ver planes disponibles')}
                                                    </a>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                </div>
                            )}
                            {auth.user ? (
                                <Link
                                    href="/admin/dashboard"
                                    className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-[#08264e] hover:bg-[#061e3d] text-white font-bold text-sm transition-all shadow-md hover:shadow-lg active:scale-95"
                                >
                                    <Laptop className="w-4 h-4" />
                                    {__('Ir al Dashboard')}
                                </Link>
                            ) : (
                                <>
                                    <Link
                                        href="/login"
                                        className="px-4 py-2 text-sm font-semibold text-slate-700 hover:text-[#08264e] transition-colors"
                                    >
                                        {__('Iniciar Sesión')}
                                    </Link>
                                    <Link
                                        href="/register"
                                        className="hidden sm:inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-gradient-to-r from-[#ff5a00] to-amber-500 hover:from-orange-600 hover:to-amber-600 text-white font-bold text-sm transition-all shadow-md shadow-orange-500/20 hover:shadow-orange-500/30 active:scale-95"
                                    >
                                        <Sparkles className="w-4 h-4" />
                                        {__('Probar 7 Días Gratis')}
                                    </Link>
                                </>
                            )}
                            <button
                                type="button"
                                onClick={() => setMobileMenuOpen((prev) => !prev)}
                                className="lg:hidden inline-flex items-center justify-center w-10 h-10 rounded-xl border border-slate-200 bg-white text-slate-700 hover:bg-slate-50"
                                aria-label="Menu"
                            >
                                {mobileMenuOpen ? <X className="w-5 h-5" /> : <Menu className="w-5 h-5" />}
                            </button>
                        </div>
                    </div>
                    {mobileMenuOpen && (
                        <div className="lg:hidden border-t border-slate-200 bg-white/95 backdrop-blur-xl px-4 py-4 space-y-3 shadow-lg">
                            <div className="grid grid-cols-2 gap-2 text-sm font-semibold text-slate-700">
                                <a href="#pos-showcase" onClick={() => setMobileMenuOpen(false)} className="px-3 py-2 rounded-lg hover:bg-slate-100">{__('Punto de Venta')}</a>
                                <a href="#recepcion" onClick={() => setMobileMenuOpen(false)} className="px-3 py-2 rounded-lg hover:bg-slate-100">{__('Recepción & Taller')}</a>
                                <a href="#automatizacion" onClick={() => setMobileMenuOpen(false)} className="px-3 py-2 rounded-lg hover:bg-slate-100">{__('Automatización')}</a>
                                <a href="#features" onClick={() => setMobileMenuOpen(false)} className="px-3 py-2 rounded-lg hover:bg-slate-100">{__('Módulos')}</a>
                                <a href="#pricing" onClick={() => setMobileMenuOpen(false)} className="px-3 py-2 rounded-lg hover:bg-slate-100">{__('Planes')}</a>
                                <a href="#contact" onClick={() => setMobileMenuOpen(false)} className="px-3 py-2 rounded-lg hover:bg-slate-100">{__('Contacto')}</a>
                            </div>
                            {!auth.user && (
                                <Link
                                    href="/register"
                                    onClick={() => setMobileMenuOpen(false)}
                                    className="w-full inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl bg-gradient-to-r from-[#ff5a00] to-amber-500 text-white font-bold text-sm shadow-md"
                                >
                                    <Sparkles className="w-4 h-4" />
                                    {__('Probar 7 Días Gratis')}
                                </Link>
                            )}
                        </div>
                    )}
                </header>

                {/* ─── HERO SECTION ───────────────────────────────────────────────────────── */}
                <section id="hero" className="relative pt-10 pb-16 md:pt-16 md:pb-24">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 text-center space-y-8">
                        {/* Badge dinámico por País */}
                        <div className="inline-flex items-center gap-2 px-4 py-1.5 rounded-full bg-orange-50 border border-orange-200 text-xs font-bold text-[#ff5a00] shadow-sm">
                            <Sparkles className="w-3.5 h-3.5 text-[#ff5a00]" />
                            <span>
                                {isVenezuela
                                    ? __('Plataforma Todo-en-Uno · POS Pro · Recepción de Equipos con QR · WhatsApp Automático · Tasa BCV')
                                    : __('Plataforma Todo-en-Uno · POS con Mayoreo y Promos · Recepción con QR · WhatsApp Automático')}
                            </span>
                            <ChevronRight className="w-3.5 h-3.5" />
                        </div>

                        {/* Titular Principal H1 */}
                        <h1 className="text-4xl sm:text-6xl lg:text-7xl font-black text-[#08264e] tracking-tight max-w-5xl mx-auto leading-[1.12]">
                            {__('Automatiza tu Taller y')} <br />
                            <span className="bg-gradient-to-r from-[#ff5a00] via-orange-500 to-amber-500 bg-clip-text text-transparent">
                                {__('Vende Más Rápido en Caja')}
                            </span>
                        </h1>

                        {/* Subtítulo */}
                        <p className="text-lg sm:text-xl text-slate-600 max-w-3xl mx-auto font-normal leading-relaxed">
                            {__('Recibe equipos con fotos y checklist en segundos, envía avisos automáticos por WhatsApp, deja que tus clientes aprueben cotizaciones desde su celular y cobra en un Punto de Venta con mayoreo, promociones, multimoneda y control total de caja.')}
                        </p>

                        {/* Pills rápidos de valor */}
                        <div className="flex flex-wrap items-center justify-center gap-2.5 max-w-4xl mx-auto">
                            {[
                                { icon: Zap, text: __('POS con Mayoreo & Promociones') },
                                { icon: Camera, text: __('Recepción con 4 Fotos + QR') },
                                { icon: Smartphone, text: __('WhatsApp Automático por Estado') },
                                { icon: Mail, text: __('Aprobación Online de Cotizaciones') },
                                { icon: Bell, text: __('Alertas de Stock Bajo') },
                            ].map((pill, i) => (
                                <span
                                    key={i}
                                    className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full bg-white border border-slate-200 text-xs font-bold text-slate-700 shadow-sm"
                                >
                                    <pill.icon className="w-3.5 h-3.5 text-[#ff5a00]" />
                                    {pill.text}
                                </span>
                            ))}
                        </div>

                        {/* Botones CTA */}
                        <div className="flex flex-col sm:flex-row items-center justify-center gap-4 pt-1">
                            <Link
                                href="/register"
                                className="w-full sm:w-auto inline-flex items-center justify-center gap-3 px-8 py-4 rounded-2xl bg-gradient-to-r from-[#ff5a00] to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white font-black text-base shadow-xl shadow-orange-500/25 hover:shadow-orange-500/40 transition-all hover:scale-[1.02] active:scale-95"
                            >
                                <span>{__('Probar Gratis 7 Días')}</span>
                                <ArrowRight className="w-5 h-5" />
                            </Link>
                            <a
                                href="#pos-showcase"
                                className="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-8 py-4 rounded-2xl bg-white hover:bg-slate-100 border border-slate-300 text-[#08264e] font-bold text-base shadow-sm transition-all hover:scale-[1.02]"
                            >
                                <Zap className="w-4 h-4 text-[#ff5a00]" />
                                <span>{__('Explorar la Plataforma')}</span>
                            </a>
                        </div>

                        {/* Garantía */}
                        <div className="flex flex-wrap items-center justify-center gap-x-6 gap-y-2 text-xs font-semibold text-slate-500 pt-1">
                            <span className="flex items-center gap-1.5">
                                <CheckCircle2 className="w-4 h-4 text-emerald-600" />
                                {__('Sin tarjeta de crédito')}
                            </span>
                            <span className="hidden sm:inline">•</span>
                            <span className="flex items-center gap-1.5">
                                <CheckCircle2 className="w-4 h-4 text-emerald-600" />
                                {__('Listo para operar en 2 minutos')}
                            </span>
                            <span className="hidden sm:inline">•</span>
                            <span className="flex items-center gap-1.5">
                                <CheckCircle2 className="w-4 h-4 text-emerald-600" />
                                {__('Base de datos 100% dedicada por empresa')}
                            </span>
                        </div>

                        {/* SCREENSHOT INTERACTIVO REAL DE FIXSALE */}
                        <div className="pt-6 max-w-6xl mx-auto relative group">
                            {/* Selector de Vistas Reales */}
                            <div className="inline-flex flex-wrap items-center justify-center gap-1.5 p-1.5 rounded-2xl bg-white border border-slate-200 shadow-md mb-5">
                                {[
                                    { id: 'pos' as const, label: __('Terminal POS Pro'), icon: Zap },
                                    { id: 'cobro' as const, label: __('Cobro Mixto & Divisas'), icon: CreditCard },
                                    { id: 'dashboard' as const, label: __('Panel Analítico'), icon: TrendingUp },
                                ].map((tab) => (
                                    <button
                                        key={tab.id}
                                        type="button"
                                        onClick={() => setHeroTab(tab.id)}
                                        className={`inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs sm:text-sm font-bold transition-all ${
                                            heroTab === tab.id
                                                ? 'bg-[#08264e] text-white shadow-md'
                                                : 'text-slate-600 hover:bg-slate-100 hover:text-[#08264e]'
                                        }`}
                                    >
                                        <tab.icon className={`w-4 h-4 ${heroTab === tab.id ? 'text-[#ff5a00]' : 'text-slate-400'}`} />
                                        {tab.label}
                                    </button>
                                ))}
                            </div>

                            <div className="relative">
                                <div className="absolute -inset-1.5 bg-gradient-to-r from-[#08264e] via-[#ff5a00] to-[#08264e] rounded-3xl blur-2xl opacity-20 group-hover:opacity-35 transition-all duration-500" />
                                <div className="relative bg-white border border-slate-200/80 rounded-2xl overflow-hidden shadow-2xl text-left">
                                    {/* Barra superior de ventana estilo navegador */}
                                    <div className="flex items-center justify-between border-b border-slate-200/80 bg-slate-50/90 backdrop-blur-md px-4 py-3">
                                        <div className="flex items-center gap-2">
                                            <div className="w-3 h-3 rounded-full bg-rose-500/90 shadow-sm" />
                                            <div className="w-3 h-3 rounded-full bg-amber-500/90 shadow-sm" />
                                            <div className="w-3 h-3 rounded-full bg-emerald-500/90 shadow-sm" />
                                            <div className="hidden sm:flex items-center gap-1.5 text-xs font-mono text-slate-500 bg-white border border-slate-200 px-3 py-1 rounded-md ml-3 shadow-inner">
                                                <span className="text-emerald-500">🔒</span>
                                                <span>
                                                    {heroTab === 'dashboard'
                                                        ? 'https://fix-sale.com/admin/dashboard'
                                                        : 'https://fix-sale.com/admin/ventas/terminal'}
                                                </span>
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-2 sm:gap-3 text-xs font-medium">
                                            <span className="flex items-center gap-1.5 bg-emerald-50 border border-emerald-200 px-3 py-1 rounded-full text-emerald-700 font-bold shadow-sm">
                                                <span className="w-2 h-2 rounded-full bg-emerald-500 animate-pulse" />
                                                WhatsApp Active
                                            </span>
                                            <span className="hidden sm:inline-flex bg-white px-3 py-1 rounded-full text-slate-700 font-mono font-bold border border-slate-200 shadow-sm">
                                                {isVenezuela ? '💵 Tasa BCV en Vivo' : `💵 Divisa: ${currencyCode} / USD`}
                                            </span>
                                        </div>
                                    </div>

                                    {/* Contenedor de Imagen Real */}
                                    <div className="relative bg-slate-950 overflow-hidden">
                                        {heroTab === 'pos' && (
                                            <img
                                                src="/image/pos-terminal-preview.png"
                                                alt={__('Terminal POS FixSale con Mayoreo, Descuentos y Multi-Ticket')}
                                                className="w-full h-auto object-cover rounded-b-xl transition-transform duration-700 group-hover:scale-[1.005]"
                                                loading="eager"
                                            />
                                        )}
                                        {heroTab === 'cobro' && (
                                            <img
                                                src="/image/pos-cobro-preview.jpg"
                                                alt={__('Modal de Cobro Mixto, Multimoneda y Venta a Crédito en FixSale')}
                                                className="w-full h-auto object-cover rounded-b-xl transition-transform duration-700 group-hover:scale-[1.005]"
                                                loading="eager"
                                            />
                                        )}
                                        {heroTab === 'dashboard' && (
                                            <img
                                                src="/image/dashboard-preview.png"
                                                alt={__('Panel de Control y Analíticas en Vivo de FixSale')}
                                                className="w-full h-auto object-cover rounded-b-xl transition-transform duration-700 group-hover:scale-[1.005]"
                                                loading="eager"
                                            />
                                        )}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                {/* ─── BANNER DE STATS Y PERFORMANCE ────────────────────────────────────── */}
                <section className="py-12 border-y border-slate-200 bg-white shadow-inner">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                        <div className="grid grid-cols-2 lg:grid-cols-4 gap-8 text-center">
                            <div className="space-y-1">
                                <span className="text-3xl sm:text-4xl font-black text-[#ff5a00] font-mono">60s</span>
                                <p className="text-xs sm:text-sm text-slate-600 font-semibold">
                                    {__('Para recibir un equipo con fotos y QR')}
                                </p>
                            </div>
                            <div className="space-y-1">
                                <span className="text-3xl sm:text-4xl font-black text-[#08264e] font-mono">3x</span>
                                <p className="text-xs sm:text-sm text-slate-600 font-semibold">
                                    {__('Más velocidad cobrando en Punto de Venta')}
                                </p>
                            </div>
                            <div className="space-y-1">
                                <span className="text-3xl sm:text-4xl font-black text-emerald-600 font-mono">100%</span>
                                <p className="text-xs sm:text-sm text-slate-600 font-semibold">
                                    {__('Avisos WhatsApp y aprobaciones automatizadas')}
                                </p>
                            </div>
                            <div className="space-y-1">
                                <span className="text-3xl sm:text-4xl font-black text-[#ff5a00] font-mono">0</span>
                                <p className="text-xs sm:text-sm text-slate-600 font-semibold">
                                    {__('Descuadres de caja con Cierre Z por turno')}
                                </p>
                            </div>
                        </div>
                    </div>
                </section>

                {/* ─── SHOWCASE DEDICADO: PUNTO DE VENTA (POS) PRO ──────────────────────── */}
                <section id="pos-showcase" className="py-20 md:py-28 bg-gradient-to-b from-slate-50 to-white">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-14">
                        <div className="grid grid-cols-1 lg:grid-cols-12 gap-12 items-center">
                            {/* Columna Izquierda: Explicación Comercial del POS */}
                            <div className="lg:col-span-5 space-y-6 text-left">
                                <span className="inline-flex items-center gap-2 text-xs font-bold font-mono uppercase tracking-widest text-[#ff5a00] bg-orange-50 border border-orange-200 px-3.5 py-1.5 rounded-full">
                                    <Zap className="w-3.5 h-3.5" />
                                    {__('Punto de Venta (POS) de Alto Rendimiento')}
                                </span>
                                <h2 className="text-3xl sm:text-4xl font-black text-[#08264e] tracking-tight leading-tight">
                                    {__('Cobra en segundos con mayoreo, promociones y multimoneda')}
                                </h2>
                                <p className="text-slate-600 text-base leading-relaxed">
                                    {__('Diseñado para mostradores con alto flujo de clientes. Escanea códigos de barras, atiende múltiples tickets a la vez, aplica precios de mayoreo o descuentos promocionales al instante y liquida reparaciones sin salir de caja.')}
                                </p>

                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5 pt-1">
                                    {[
                                        { icon: Tag, title: __('Precio Mayoreo en 1 Clic'), desc: __('Alterna entre precio normal y mayoreo por producto o en todo el ticket.') },
                                        { icon: Percent, title: __('Descuentos & Promociones'), desc: __('Aplica ofertas por porcentaje (%) o monto fijo ($) como Buen Fin 20%.') },
                                        { icon: CreditCard, title: __('Cobro Mixto & Divisas'), desc: __('Combina efectivo, tarjeta, transferencia, USD y ventas a crédito (fiado).') },
                                        { icon: Receipt, title: __('Atajos F4–F12 & Multi-Ticket'), desc: __('Ventas en espera, verificador de precios, artículos varios e impresión térmica.') },
                                    ].map((item, idx) => (
                                        <div key={idx} className="p-4 rounded-2xl bg-white border border-slate-200/90 shadow-sm hover:border-orange-300 transition-colors space-y-1.5">
                                            <div className="flex items-center gap-2">
                                                <div className="w-8 h-8 rounded-lg bg-orange-50 text-[#ff5a00] flex items-center justify-center shrink-0">
                                                    <item.icon className="w-4 h-4" />
                                                </div>
                                                <h3 className="text-sm font-extrabold text-[#08264e]">{item.title}</h3>
                                            </div>
                                            <p className="text-xs text-slate-600 leading-relaxed">{item.desc}</p>
                                        </div>
                                    ))}
                                </div>

                                <div className="flex flex-wrap items-center gap-3 pt-2">
                                    <Link
                                        href="/register"
                                        className="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-[#08264e] hover:bg-[#061e3d] text-white font-bold text-sm shadow-lg transition-all"
                                    >
                                        {__('Probar el Punto de Venta')}
                                        <ArrowRight className="w-4 h-4" />
                                    </Link>
                                    <span className="text-xs font-semibold text-slate-500 flex items-center gap-1.5">
                                        <Lock className="w-3.5 h-3.5 text-emerald-600" />
                                        {__('Incluye Corte de Caja Z y comisiones por vendedor')}
                                    </span>
                                </div>
                            </div>

                            {/* Columna Derecha: Showcase Interactivo con las 2 Capturas Reales */}
                            <div className="lg:col-span-7 space-y-4">
                                <div className="flex items-center justify-between flex-wrap gap-2">
                                    <div className="inline-flex p-1 rounded-xl bg-slate-100 border border-slate-200">
                                        <button
                                            type="button"
                                            onClick={() => setPosPreview('terminal')}
                                            className={`px-3.5 py-1.5 rounded-lg text-xs font-bold transition-all ${
                                                posPreview === 'terminal'
                                                    ? 'bg-white text-[#08264e] shadow-sm'
                                                    : 'text-slate-600 hover:text-[#08264e]'
                                            }`}
                                        >
                                            {__('1. Pantalla Terminal POS')}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setPosPreview('cobro')}
                                            className={`px-3.5 py-1.5 rounded-lg text-xs font-bold transition-all ${
                                                posPreview === 'cobro'
                                                    ? 'bg-white text-[#08264e] shadow-sm'
                                                    : 'text-slate-600 hover:text-[#08264e]'
                                            }`}
                                        >
                                            {__('2. Modal de Cobro & Divisas')}
                                        </button>
                                    </div>
                                    <span className="text-[11px] font-mono font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-2.5 py-1 rounded-full">
                                        {__('Capturas 100% reales del sistema')}
                                    </span>
                                </div>

                                <div className="relative group">
                                    <div className="absolute -inset-2 bg-gradient-to-tr from-[#ff5a00]/20 via-indigo-500/15 to-emerald-500/20 rounded-3xl blur-xl opacity-70" />
                                    <div className="relative rounded-2xl overflow-hidden border border-slate-200 bg-white shadow-2xl">
                                        <img
                                            src={posPreview === 'terminal' ? '/image/pos-terminal-preview.png' : '/image/pos-cobro-preview.jpg'}
                                            alt={posPreview === 'terminal' ? __('Terminal POS FixSale') : __('Modal de Cobro FixSale')}
                                            className="w-full h-auto object-cover"
                                        />
                                        <div className="p-4 bg-slate-900 text-white flex flex-wrap items-center justify-between gap-2 text-xs">
                                            <span className="font-bold flex items-center gap-2">
                                                <CheckCircle2 className="w-4 h-4 text-emerald-400 shrink-0" />
                                                {posPreview === 'terminal'
                                                    ? __('Mayoreo por producto/ticket, descuentos %/$ y existencias en vivo')
                                                    : __('Atajos de cobro exacto MXN/USD, pagos mixtos, fiado y comisiones')}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => setPosPreview(posPreview === 'terminal' ? 'cobro' : 'terminal')}
                                                className="text-orange-400 hover:text-orange-300 font-bold inline-flex items-center gap-1"
                                            >
                                                {posPreview === 'terminal' ? __('Ver pantalla de cobro') : __('Ver terminal POS')}
                                                <ArrowRight className="w-3.5 h-3.5" />
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                {/* ─── SECCIÓN: RECEPCIÓN DE EQUIPOS & FLUJO AUTOMATIZADO DE TALLER ──────── */}
                <section id="recepcion" className="py-20 md:py-24 bg-slate-900 text-white border-y border-slate-800 relative overflow-hidden">
                    <div className="absolute top-0 right-0 w-[500px] h-[500px] bg-blue-500/10 rounded-full blur-3xl pointer-events-none" />
                    <div className="absolute bottom-0 left-0 w-[500px] h-[500px] bg-orange-500/10 rounded-full blur-3xl pointer-events-none" />

                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 relative z-10 space-y-16">
                        {/* Encabezado */}
                        <div className="text-center space-y-4 max-w-3xl mx-auto">
                            <span className="inline-flex items-center gap-2 text-xs font-bold font-mono uppercase tracking-widest text-orange-400 bg-orange-500/10 border border-orange-500/30 px-3.5 py-1.5 rounded-full">
                                <Wrench className="w-3.5 h-3.5" />
                                {__('Recepción de Equipos & Taller de Punta a Punta')}
                            </span>
                            <h2 className="text-3xl sm:text-5xl font-black text-white tracking-tight leading-tight">
                                {__('Control total desde que entra el equipo hasta que se entrega')}
                            </h2>
                            <p className="text-slate-300 text-base sm:text-lg">
                                {__('Elimina libretas, malentendidos con clientes y llamadas repetitivas. Cada paso dispara automáticamente tickets, evidencias, avisos y actualización de inventario.')}
                            </p>
                        </div>

                        {/* Timeline de 5 Pasos del Flujo */}
                        <div className="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-5 gap-4">
                            {[
                                {
                                    step: '01',
                                    icon: Camera,
                                    color: 'text-orange-400 bg-orange-500/15 border-orange-500/30',
                                    title: __('Recepción + 4 Fotos'),
                                    desc: __('Registra cliente, marca/modelo, IMEI, patrón de desbloqueo, checklist de preservicio y 4 fotos de evidencia.'),
                                },
                                {
                                    step: '02',
                                    icon: Printer,
                                    color: 'text-blue-400 bg-blue-500/15 border-blue-500/30',
                                    title: __('Ticket + Etiqueta QR'),
                                    desc: __('Imprime en 1 clic el comprobante del cliente y el sticker adhesivo con QR para identificar el equipo en taller.'),
                                },
                                {
                                    step: '03',
                                    icon: QrCode,
                                    color: 'text-emerald-400 bg-emerald-500/15 border-emerald-500/30',
                                    title: __('Aprobación Online'),
                                    desc: __('El cliente revisa su presupuesto desde su celular y aprueba o rechaza en 1 clic. Te llega alerta inmediata al panel.'),
                                },
                                {
                                    step: '04',
                                    icon: ClipboardCheck,
                                    color: 'text-purple-400 bg-purple-500/15 border-purple-500/30',
                                    title: __('Repuestos & Control QC'),
                                    desc: __('Asigna refacciones (se descuentan solas del inventario), ajusta costos y completa el checklist de calidad.'),
                                },
                                {
                                    step: '05',
                                    icon: ShieldCheck,
                                    color: 'text-amber-400 bg-amber-500/15 border-amber-500/30',
                                    title: __('Cobro POS & Garantía'),
                                    desc: __('Cobra anticipos o saldo final directo en caja, entrega reporte PDF profesional y controla los días de garantía.'),
                                },
                            ].map((s, idx) => (
                                <div key={idx} className="bg-slate-800/70 border border-slate-700/80 rounded-2xl p-5 space-y-3 hover:border-orange-500/50 transition-all">
                                    <div className="flex items-center justify-between">
                                        <div className={`w-10 h-10 rounded-xl border flex items-center justify-center ${s.color}`}>
                                            <s.icon className="w-5 h-5" />
                                        </div>
                                        <span className="text-xs font-mono font-black text-slate-500">PASO {s.step}</span>
                                    </div>
                                    <h3 className="text-sm font-black text-white">{s.title}</h3>
                                    <p className="text-xs text-slate-300 leading-relaxed">{s.desc}</p>
                                </div>
                            ))}
                        </div>

                        {/* Tarjeta Destacada: Portal QR + Aprobación Online */}
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-10 items-center pt-4">
                            <div className="flex justify-center">
                                <div className="w-full max-w-md bg-slate-800/90 border border-slate-700/80 backdrop-blur-xl rounded-3xl p-6 shadow-2xl space-y-5 text-left font-sans">
                                    <div className="flex items-center justify-between border-b border-slate-700 pb-4">
                                        <div>
                                            <span className="px-2.5 py-1 rounded-md text-[11px] font-mono font-bold bg-blue-500/20 text-blue-300 border border-blue-500/30">
                                                ORDEN #REP-000506
                                            </span>
                                            <h4 className="text-lg font-bold text-white mt-1.5">iPhone 14 Pro Max · Display OLED</h4>
                                            <p className="text-xs text-slate-400">Cliente: Carlos Mendoza · Garantía 30 días</p>
                                        </div>
                                        <div className="w-12 h-12 rounded-xl bg-slate-900 border border-slate-700 p-1 flex items-center justify-center shadow-inner">
                                            <QrCode className="w-8 h-8 text-orange-400" />
                                        </div>
                                    </div>

                                    <div className="flex items-center justify-between bg-emerald-950/60 border border-emerald-500/40 p-3.5 rounded-xl">
                                        <div className="flex items-center gap-2.5">
                                            <span className="relative flex h-3 w-3">
                                                <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                                                <span className="relative inline-flex rounded-full h-3 w-3 bg-emerald-500"></span>
                                            </span>
                                            <div>
                                                <p className="text-[11px] font-bold text-emerald-300 uppercase tracking-wider">{__('Portal Web del Cliente')}</p>
                                                <p className="text-sm font-black text-white">{__('Presupuesto Aprobado ✓')}</p>
                                            </div>
                                        </div>
                                        <span className="text-xs font-mono font-bold text-emerald-300 bg-emerald-500/20 px-2.5 py-1 rounded-full">
                                            $2,200.00
                                        </span>
                                    </div>

                                    <div className="space-y-2.5 bg-slate-900/70 p-4 rounded-xl border border-slate-700/60 text-xs">
                                        <p className="text-slate-400 font-bold uppercase tracking-wider text-[10px]">{__('Evidencias & Pruebas Registradas')}</p>
                                        <div className="grid grid-cols-2 gap-2 text-slate-300">
                                            <div className="flex items-center gap-1.5 text-emerald-400"><CheckCircle2 className="w-3.5 h-3.5" /><span className="text-white">4 Fotos de Ingreso</span></div>
                                            <div className="flex items-center gap-1.5 text-emerald-400"><CheckCircle2 className="w-3.5 h-3.5" /><span className="text-white">Checklist Preservicio</span></div>
                                            <div className="flex items-center gap-1.5 text-emerald-400"><CheckCircle2 className="w-3.5 h-3.5" /><span className="text-white">Repuesto Asignado</span></div>
                                            <div className="flex items-center gap-1.5 text-emerald-400"><CheckCircle2 className="w-3.5 h-3.5" /><span className="text-white">Control Calidad QC</span></div>
                                        </div>
                                    </div>

                                    {/* Alerta que recibe el admin */}
                                    <div className="flex items-center gap-3 bg-indigo-950/60 border border-indigo-500/40 rounded-xl p-3 text-xs">
                                        <div className="w-8 h-8 rounded-lg bg-emerald-600 text-white flex items-center justify-center shrink-0">
                                            <Mail className="w-4 h-4" />
                                        </div>
                                        <div>
                                            <p className="font-bold text-white">{__('Aviso instantáneo en tu panel admin')}</p>
                                            <p className="text-[11px] text-slate-300">{__('La orden pasa sola a "En Reparación" y te notifica en la barra superior.')}</p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div className="space-y-6 text-left">
                                <h3 className="text-2xl sm:text-3xl font-black text-white leading-tight">
                                    {__('Cero reclamos por rayones y aprobaciones de presupuesto sin perseguir al cliente')}
                                </h3>
                                <p className="text-slate-300 text-base leading-relaxed">
                                    {__('Respalda cada recepción con fotografías de los 4 ángulos y firma/checklist de ingreso. Cuando envías el presupuesto, tu cliente puede aprobarlo desde su teléfono y el sistema actualiza automáticamente el estatus del taller.')}
                                </p>
                                <div className="space-y-3">
                                    {[
                                        __('Catálogo de servicios filtrable por Marca y Modelo para cotizar en segundos.'),
                                        __('Cálculo automático de comisiones para técnicos al finalizar reparaciones.'),
                                        __('Expediente completo con línea de tiempo, historial de WhatsApp y Reporte PDF.'),
                                    ].map((txt, i) => (
                                        <div key={i} className="flex items-start gap-3 text-sm text-slate-200 font-medium">
                                            <CheckCircle2 className="w-5 h-5 text-orange-400 shrink-0 mt-0.5" />
                                            <span>{txt}</span>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                {/* ─── SECCIÓN: AUTOMATIZACIÓN & NOTIFICACIONES INTELIGENTES ─────────────── */}
                <section id="automatizacion" className="py-20 md:py-28 bg-white border-b border-slate-200">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-16">
                        <div className="text-center space-y-4 max-w-3xl mx-auto">
                            <span className="inline-flex items-center gap-2 text-xs font-bold font-mono uppercase tracking-widest text-emerald-700 bg-emerald-50 border border-emerald-200 px-3.5 py-1.5 rounded-full">
                                <Workflow className="w-3.5 h-3.5" />
                                {__('Automatización & Notificaciones en Tiempo Real')}
                            </span>
                            <h2 className="text-3xl sm:text-5xl font-black text-[#08264e] tracking-tight leading-tight">
                                {__('Deja que FixSale trabaje en segundo plano por ti')}
                            </h2>
                            <p className="text-slate-600 text-base sm:text-lg">
                                {__('Cada evento importante dispara notificaciones automáticas por WhatsApp y alertas inteligentes en tu panel para que nunca pierdas una venta ni un seguimiento.')}
                            </p>
                        </div>

                        {/* Simulador Interactivo de 4 Tipos de Notificaciones */}
                        <div className="grid grid-cols-1 lg:grid-cols-12 gap-10 items-center bg-slate-50 border border-slate-200 rounded-3xl p-6 sm:p-10">
                            <div className="lg:col-span-6 space-y-3 text-left">
                                <p className="text-xs font-black uppercase tracking-wider text-slate-400 pb-1">
                                    {__('Haz clic para previsualizar cada notificación automática')}
                                </p>
                                {[
                                    {
                                        id: 'whatsapp_status' as const,
                                        icon: Smartphone,
                                        badge: 'WhatsApp Automático',
                                        title: __('Avisos de Cambio de Estado en Taller'),
                                        desc: __('Al cambiar el estatus de una orden (Recibido, Presupuesto, Listo para Entrega), se envía automáticamente el mensaje formateado con enlace al portal QR.'),
                                    },
                                    {
                                        id: 'portal_approval' as const,
                                        icon: Mail,
                                        badge: 'Bandeja en Navbar',
                                        title: __('Notificación de Aprobación del Cliente'),
                                        desc: __('Cuando el cliente aprueba o rechaza su cotización desde el portal web, aparece un aviso inmediato en el ícono de carta de tu panel.'),
                                    },
                                    {
                                        id: 'stock_alert' as const,
                                        icon: Bell,
                                        badge: 'Alerta de Inventario',
                                        title: __('Avisos de Stock Bajo & Reabastecimiento'),
                                        desc: __('Detecta automáticamente productos y refacciones por debajo del stock mínimo y genera reporte PDF listo para pedir a proveedores.'),
                                    },
                                    {
                                        id: 'welcome_otp' as const,
                                        icon: Lock,
                                        badge: 'Seguridad & Onboarding',
                                        title: __('Credenciales de Bienvenida y Códigos OTP'),
                                        desc: __('Envía accesos al instante a nuevos empleados y protege la recuperación de contraseñas con códigos OTP por WhatsApp.'),
                                    },
                                ].map((tab) => (
                                    <button
                                        key={tab.id}
                                        type="button"
                                        onClick={() => setNotifTab(tab.id)}
                                        className={`w-full text-left p-4 rounded-2xl border transition-all flex items-start gap-3.5 ${
                                            notifTab === tab.id
                                                ? 'bg-white border-[#ff5a00] shadow-lg ring-1 ring-[#ff5a00]/20'
                                                : 'bg-white/60 border-slate-200 hover:bg-white hover:border-slate-300'
                                        }`}
                                    >
                                        <div className={`w-10 h-10 rounded-xl flex items-center justify-center shrink-0 ${
                                            notifTab === tab.id ? 'bg-[#ff5a00] text-white' : 'bg-slate-100 text-slate-600'
                                        }`}>
                                            <tab.icon className="w-5 h-5" />
                                        </div>
                                        <div className="space-y-1">
                                            <span className="text-[10px] font-mono font-bold uppercase tracking-wider text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded">
                                                {tab.badge}
                                            </span>
                                            <h3 className="text-sm font-black text-[#08264e]">{tab.title}</h3>
                                            <p className="text-xs text-slate-600 leading-relaxed">{tab.desc}</p>
                                        </div>
                                    </button>
                                ))}
                            </div>

                            {/* Preview Dinámico */}
                            <div className="lg:col-span-6 flex justify-center">
                                {(notifTab === 'whatsapp_status' || notifTab === 'welcome_otp') ? (
                                    <div className="w-full max-w-sm bg-slate-900 border-8 border-slate-800 rounded-[40px] shadow-2xl p-3 overflow-hidden font-sans text-left">
                                        <div className="w-28 h-4 bg-slate-800 rounded-b-xl mx-auto mb-3" />
                                        <div className="bg-emerald-700 text-white p-3 rounded-t-2xl flex items-center gap-3 shadow">
                                            <img
                                                src="/image/logo/2.png"
                                                alt="FixSale"
                                                className="w-10 h-10 rounded-full object-cover border-2 border-white bg-white"
                                            />
                                            <div>
                                                <p className="font-bold text-sm">Tu Negocio · FixSale</p>
                                                <p className="text-[10px] text-emerald-200 font-mono">WhatsApp Engine Conectado</p>
                                            </div>
                                        </div>
                                        <div className="bg-[#e5ddd5] p-4 rounded-b-2xl space-y-3 min-h-[290px]">
                                            {notifTab === 'whatsapp_status' ? (
                                                <div className="bg-white text-slate-800 p-3.5 rounded-2xl rounded-tl-none text-xs space-y-2 shadow-sm">
                                                    <p className="font-bold text-emerald-700">✅ ¡Tu equipo está LISTO PARA ENTREGA!</p>
                                                    <p>Hola <strong>Carlos Mendoza</strong>, tu <strong>iPhone 14 Pro Max</strong> (Orden <strong>#REP-000506</strong>) ha sido reparado y probado con éxito.</p>
                                                    <div className="bg-slate-50 p-2.5 rounded-lg border border-slate-200 space-y-1 text-[11px]">
                                                        <p>🔧 Servicio: Cambio de Pantalla OLED</p>
                                                        <p>💰 Total: $2,200.00 · Anticipo: $500.00</p>
                                                        <p>📌 Saldo restante: <strong>$1,700.00</strong></p>
                                                    </div>
                                                    <p className="text-emerald-700 underline font-bold text-[11px]">🌐 Consultar ticket y garantía: fix-sale.com/reparaciones/consultar</p>
                                                    <span className="text-[9px] text-slate-400 text-right block">11:20 AM ✓✓</span>
                                                </div>
                                            ) : (
                                                <div className="bg-white text-slate-800 p-3.5 rounded-2xl rounded-tl-none text-xs space-y-2 font-mono shadow-sm">
                                                    <p className="font-bold text-emerald-700">🌟 ¡Bienvenido(a) a FixSale! 🌟</p>
                                                    <p>Hola <span className="font-bold text-slate-900">Juan Pérez</span>, aquí tienes tus accesos:</p>
                                                    <div className="bg-slate-50 p-2.5 rounded-lg border border-slate-200 space-y-1 text-[11px]">
                                                        <p>📧 Correo: jperez@tunegocio.com</p>
                                                        <p>🔒 Contraseña temporal: ********</p>
                                                        <p>🔐 Código OTP: <strong>8492-1047</strong></p>
                                                    </div>
                                                    <p className="text-emerald-700 underline font-bold">🌐 https://fix-sale.com/login</p>
                                                    <span className="text-[9px] text-slate-400 text-right block">10:45 AM ✓✓</span>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                ) : (
                                    <div className="w-full max-w-md bg-white border border-slate-200 rounded-3xl shadow-2xl overflow-hidden text-left">
                                        <div className="bg-[#08264e] text-white px-5 py-3.5 flex items-center justify-between">
                                            <div className="flex items-center gap-2 text-sm font-bold">
                                                {notifTab === 'portal_approval' ? (
                                                    <>
                                                        <Mail className="w-4 h-4 text-emerald-400" />
                                                        <span>{__('Confirmaciones del Portal Web')}</span>
                                                    </>
                                                ) : (
                                                    <>
                                                        <Bell className="w-4 h-4 text-rose-400" />
                                                        <span>{__('Alertas de Inventario')}</span>
                                                    </>
                                                )}
                                            </div>
                                            <span className={`px-2 py-0.5 rounded-full text-[10px] font-black ${
                                                notifTab === 'portal_approval' ? 'bg-emerald-500 text-white' : 'bg-rose-500 text-white'
                                            }`}>
                                                {notifTab === 'portal_approval' ? '2 nuevas' : '3 alertas'}
                                            </span>
                                        </div>
                                        <div className="divide-y divide-slate-100 p-2">
                                            {notifTab === 'portal_approval' ? (
                                                <>
                                                    <div className="p-3.5 rounded-xl bg-emerald-50/70 flex items-start gap-3">
                                                        <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" />
                                                        <div className="space-y-0.5">
                                                            <p className="text-xs font-black text-[#08264e]">REP-000506 · Carlos Mendoza</p>
                                                            <p className="text-xs font-bold text-emerald-700">{__('Aprobó la cotización desde el portal ($2,200.00)')}</p>
                                                            <p className="text-[11px] text-slate-500">iPhone 14 Pro Max · Hace 2 minutos</p>
                                                        </div>
                                                    </div>
                                                    <div className="p-3.5 rounded-xl bg-emerald-50/40 flex items-start gap-3 mt-1">
                                                        <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" />
                                                        <div className="space-y-0.5">
                                                            <p className="text-xs font-black text-[#08264e]">REP-000511 · Ana Sofía Ruiz</p>
                                                            <p className="text-xs font-bold text-emerald-700">{__('Aprobó la cotización desde el portal ($1,350.00)')}</p>
                                                            <p className="text-[11px] text-slate-500">Samsung Galaxy S23 · Hace 14 minutos</p>
                                                        </div>
                                                    </div>
                                                </>
                                            ) : (
                                                <>
                                                    <div className="p-3.5 rounded-xl bg-rose-50/70 flex items-start gap-3">
                                                        <Package className="w-5 h-5 text-rose-600 shrink-0 mt-0.5" />
                                                        <div className="space-y-0.5">
                                                            <p className="text-xs font-black text-[#08264e]">Display OLED iPhone 13</p>
                                                            <p className="text-xs font-bold text-rose-700">{__('Stock actual: 1 unidad (Mínimo: 5)')}</p>
                                                            <p className="text-[11px] text-slate-500">{__('Clic para ver reporte de reabastecimiento PDF →')}</p>
                                                        </div>
                                                    </div>
                                                    <div className="p-3.5 rounded-xl bg-amber-50/60 flex items-start gap-3 mt-1">
                                                        <Package className="w-5 h-5 text-amber-600 shrink-0 mt-0.5" />
                                                        <div className="space-y-0.5">
                                                            <p className="text-xs font-black text-[#08264e]">Batería Alta Calidad iPhone 12</p>
                                                            <p className="text-xs font-bold text-amber-700">{__('Stock actual: 2 unidades (Mínimo: 4)')}</p>
                                                            <p className="text-[11px] text-slate-500">{__('Descontada automáticamente por orden de taller')}</p>
                                                        </div>
                                                    </div>
                                                </>
                                            )}
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* 6 Procesos Automatizados */}
                        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                            {[
                                {
                                    icon: Package,
                                    title: __('Descuento Automático de Inventario & Kardex'),
                                    desc: __('Cada venta en POS o repuesto usado en una reparación descuenta stock y registra su movimiento en el Kardex automáticamente.'),
                                },
                                {
                                    icon: Users,
                                    title: __('Comisiones Automáticas de Equipo'),
                                    desc: __('Calcula al instante las comisiones de vendedores en caja y de técnicos por reparaciones entregadas, listas para liquidar en nómina.'),
                                },
                                {
                                    icon: Lock,
                                    title: __('Arqueo de Caja & Cierre Z sin Errores'),
                                    desc: __('Suma ventas, anticipos, abonos, entradas y salidas por método de pago, deduciendo ventas anuladas automáticamente.'),
                                },
                                {
                                    icon: Coins,
                                    title: isVenezuela ? __('Sincronización de Tasa BCV en 1 Clic') : __('Conversión Automática de Divisas'),
                                    desc: isVenezuela
                                        ? __('Actualiza la tasa oficial del BCV al abrir caja y muestra montos convertidos en tiempo real en cada ticket.')
                                        : __('Ingresa el tipo de cambio al abrir caja y visualiza equivalencias en USD y moneda local en tiempo real.'),
                                },
                                {
                                    icon: FileSpreadsheet,
                                    title: __('Contabilidad y Libros Fiscales Auto-generados'),
                                    desc: __('Libro Diario, Libro Mayor, Balance General, P&L y exportación Excel profesional de 10 pestañas sin trabajo manual.'),
                                },
                                {
                                    icon: Bot,
                                    title: __('Asistente Inteligente Integrado'),
                                    desc: __('Consulta métricas, busca órdenes de reparación o ejecuta acciones rápidas directamente desde el asistente integrado en tu panel.'),
                                },
                            ].map((auto, i) => (
                                <div key={i} className="p-6 rounded-2xl bg-slate-50 border border-slate-200 hover:border-orange-300 hover:bg-white hover:shadow-md transition-all space-y-3 text-left">
                                    <div className="w-10 h-10 rounded-xl bg-white border border-slate-200 text-[#ff5a00] flex items-center justify-center shadow-sm">
                                        <auto.icon className="w-5 h-5" />
                                    </div>
                                    <h3 className="text-base font-extrabold text-[#08264e]">{auto.title}</h3>
                                    <p className="text-xs text-slate-600 leading-relaxed">{auto.desc}</p>
                                </div>
                            ))}
                        </div>
                    </div>
                </section>

                {/* ─── SECCIÓN DE CARACTERÍSTICAS PRINCIPALES ─────────────────────────────── */}
                <section id="features" className="py-20 md:py-28">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-16">
                        <div className="text-center space-y-4 max-w-3xl mx-auto">
                            <span className="text-xs font-bold font-mono uppercase tracking-widest text-[#ff5a00] bg-orange-50 border border-orange-200 px-3.5 py-1.5 rounded-full">
                                {__('Módulos Potentes')}
                            </span>
                            <h2 className="text-3xl sm:text-5xl font-black text-[#08264e] tracking-tight">
                                {__('Diseñado para resolver los desafíos reales de tu negocio')}
                            </h2>
                            <p className="text-slate-600 text-base sm:text-lg">
                                {__('Cada herramienta está optimizada para acelerar las operaciones diarias, evitar descuidos de dinero y conectar a tu equipo.')}
                            </p>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
                            {/* Card 1: POS */}
                            <div id="pos" className="bg-white border border-slate-200 hover:border-orange-400 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-orange-50 border border-orange-200 text-[#ff5a00] flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <Zap className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">{__('Punto de Venta Eleventa / POS')}</h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Ventas ágiles con teclado físico (F4-F12), escáner predictivo, artículos varios e impresión directa en ticketera térmica.')}
                                </p>
                            </div>

                            {/* Card 2: Servicio Técnico & Taller */}
                            <div id="taller" className="bg-white border border-slate-200 hover:border-blue-500 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-blue-50 border border-blue-200 text-blue-600 flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <Wrench className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">{__('Servicio Técnico & Taller con QR')}</h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Recepción de equipos con checklist de ingreso, asignación de repuestos, cálculo de comisiones y tracking público en vivo por código QR.')}
                                </p>
                            </div>

                            {/* Card 3: WhatsApp Engine */}
                            <div id="whatsapp" className="bg-white border border-slate-200 hover:border-emerald-400 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-600 flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <Smartphone className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">{__('WhatsApp Engine Integrado')}</h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Envío automático de mensajes de bienvenida con credenciales, comprobantes de compra, estatus de reparación y códigos OTP.')}
                                </p>
                            </div>

                            {/* Card 4: Multi-Tenant Database */}
                            <div className="bg-white border border-slate-200 hover:border-cyan-500 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-cyan-50 border border-cyan-200 text-cyan-600 flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <Database className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">{__('Cloud Multi-Tenant 100% Aislado')}</h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Cada empresa dispone de su propia base de datos dedicada. Privacidad total, máxima seguridad y rendimiento optimizado sin esquemas compartidos.')}
                                </p>
                            </div>

                            {/* Card 5: Roles y Permisos Granulares */}
                            <div className="bg-white border border-slate-200 hover:border-indigo-500 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-indigo-50 border border-indigo-200 text-indigo-600 flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <ShieldCheck className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">{__('Roles & 100+ Permisos por Sector')}</h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Control de acceso granular por equipos: Administradores, Técnicos, Cajeros y Vendedores con más de 100 permisos clasificados por módulos.')}
                                </p>
                            </div>

                            {/* Card 6: Arqueo de Caja */}
                            <div className="bg-white border border-slate-200 hover:border-rose-400 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-rose-50 border border-rose-200 text-rose-600 flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <Lock className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">{__('Arqueo Estricto por Aperturador')}</h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Seguridad financiera garantizada: Únicamente el usuario que realiza la apertura de caja puede efectuar el Cierre Z del turno.')}
                                </p>
                            </div>

                            {/* Card 7: Multimoneda / BCV */}
                            <div className="bg-white border border-slate-200 hover:border-amber-400 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-amber-50 border border-amber-200 text-amber-600 flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <Coins className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">
                                    {isVenezuela ? __('Tasa Oficial BCV & Divisas') : __('Multimoneda & Conversión Dinámica')}
                                </h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {isVenezuela
                                        ? __('Consulta y actualización automática de la tasa oficial del Banco Central de Venezuela (BCV) en dólares y bolívares.')
                                        : __('Gestión de múltiples monedas y tipo de cambio configurable en tiempo real para cotizar y cobrar sin errores.')}
                                </p>
                            </div>

                            {/* Card 8: Inventario */}
                            <div className="bg-white border border-slate-200 hover:border-orange-400 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-orange-50 border border-orange-200 text-[#ff5a00] flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <Package className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">{__('Inventario & Alertas de Stock')}</h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Control de existencias mínimas, compras a proveedores, categorías, marcas, códigos de barras y servicios de reparación.')}
                                </p>
                            </div>

                            {/* Card 9: Ventas a Crédito */}
                            <div className="bg-white border border-slate-200 hover:border-emerald-400 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-600 flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <Wallet className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">{__('Ventas a Crédito y Cobranza')}</h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Gestión de límites de crédito por cliente, registro de abonos y cuentas por cobrar con impacto directo en caja.')}
                                </p>
                            </div>

                            {/* Card 10: Contabilidad Completa & Libros Fiscales */}
                            <div className="bg-white border border-slate-200 hover:border-purple-400 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-purple-50 border border-purple-200 text-purple-600 flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <FileSpreadsheet className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">{__('Contabilidad & Libros Fiscales')}</h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Plan de Cuentas, Libro Diario, Libro Mayor, Balance General, P&L, Libros IVA/IGTF y exportación Excel (.xlsx) de 10 pestañas.')}
                                </p>
                            </div>

                            {/* Card 11: Telemetría & Monitoreo en Vivo */}
                            <div className="bg-white border border-slate-200 hover:border-teal-400 p-8 rounded-2xl space-y-4 shadow-sm hover:shadow-lg transition-all hover:-translate-y-1 group">
                                <div className="w-12 h-12 rounded-xl bg-teal-50 border border-teal-200 text-teal-600 flex items-center justify-center group-hover:scale-110 transition-transform">
                                    <Activity className="w-6 h-6" />
                                </div>
                                <h3 className="text-xl font-bold text-[#08264e]">{__('Monitoreo en Vivo & Telemetría')}</h3>
                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Métricas 100% reales de CPU, memoria RAM, rendimiento de red, logs del sistema y Terminal Artisan integrada para máxima estabilidad.')}
                                </p>
                            </div>
                        </div>
                    </div>
                </section>

                {/* ─── BANNER CTA DE CONVERSIÓN ANTES DE PLANES ──────────────────────────── */}
                <section className="py-16 bg-gradient-to-r from-[#08264e] via-[#0c3468] to-[#08264e] text-white relative overflow-hidden">
                    <div className="absolute -right-24 -top-24 w-80 h-80 bg-[#ff5a00]/20 rounded-full blur-3xl pointer-events-none" />
                    <div className="absolute -left-24 -bottom-24 w-80 h-80 bg-emerald-500/15 rounded-full blur-3xl pointer-events-none" />
                    <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 relative z-10 text-center space-y-6">
                        <span className="inline-flex items-center gap-2 px-4 py-1.5 rounded-full bg-white/10 border border-white/20 text-xs font-bold text-orange-300">
                            <Sparkles className="w-3.5 h-3.5" />
                            {__('Empieza hoy sin riesgo · 7 días gratis')}
                        </span>
                        <h2 className="text-3xl sm:text-4xl font-black tracking-tight leading-tight">
                            {__('¿Listo para profesionalizar tu taller y vender más rápido?')}
                        </h2>
                        <p className="text-slate-300 text-base max-w-2xl mx-auto">
                            {__('Configura tu cuenta en 2 minutos, conecta tu WhatsApp con un código QR y empieza a recibir equipos y cobrar en caja hoy mismo.')}
                        </p>
                        <div className="flex flex-col sm:flex-row items-center justify-center gap-4 pt-2">
                            <Link
                                href="/register"
                                className="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-8 py-4 rounded-2xl bg-gradient-to-r from-[#ff5a00] to-amber-500 hover:from-orange-600 hover:to-amber-600 text-white font-black text-sm sm:text-base shadow-xl shadow-orange-500/30 transition-all hover:scale-[1.02]"
                            >
                                <span>{__('Crear Mi Cuenta Gratis')}</span>
                                <ArrowRight className="w-4 h-4" />
                            </Link>
                            <a
                                href="#contact"
                                className="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-8 py-4 rounded-2xl bg-white/10 hover:bg-white/20 border border-white/25 text-white font-bold text-sm sm:text-base transition-all"
                            >
                                <MessageSquare className="w-4 h-4 text-emerald-400" />
                                <span>{__('Solicitar Demo Personalizada')}</span>
                            </a>
                        </div>
                    </div>
                </section>

                {/* ─── SECCIÓN DE PRECIOS & PLANES COMPLETA ─────────────────────────────── */}
                <section id="pricing" className="py-20 md:py-28 bg-slate-50/50">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-14">
                        {/* Encabezado de la Sección */}
                        <div className="text-center space-y-4 max-w-3xl mx-auto">
                            <span className="inline-block text-xs font-bold font-mono uppercase tracking-widest text-[#ff5a00] bg-orange-50 border border-orange-200 px-3.5 py-1.5 rounded-full shadow-sm">
                                {__('🔥 PRECIO EXCLUSIVO DE LANZAMIENTO')}
                            </span>
                            <h2 className="text-3xl sm:text-5xl font-black text-[#08264e] tracking-tight leading-tight">
                                {__('Plan Anual de Lanzamiento')}
                            </h2>
                            <p className="text-slate-600 text-base sm:text-lg leading-relaxed">
                                {__('Buscamos 5 negocios mexicanos que quieran ser nuestros primeros usuarios y participar en la evolución del sistema con sus ideas y sugerencias.')}
                            </p>
                        </div>

                        {/* Tarjetas Dinámicas desde Base de Datos */}
                        {(() => {
                            const activePlans = (pageProps.planes && pageProps.planes.length > 0)
                                ? pageProps.planes.filter((p: any) => p.activo !== false && !p.esta_expirado)
                                : [
                                    {
                                        id: 1,
                                        nombre: 'Plan Prueba',
                                        descripcion: '7 días de acceso completo para evaluar todas las herramientas de tu negocio sin tarjeta de crédito.',
                                        precio_regular_mensual: 0,
                                        precio_promocional_mensual: 0,
                                        ciclo_meses: 0,
                                        tiene_promocion: false,
                                        sucursales_incluidas: 1,
                                        precio_sucursal_extra_mensual: 84.72,
                                    },
                                    {
                                        id: 2,
                                        nombre: 'Plan Anual',
                                        descripcion: 'Buscamos 5 negocios mexicanos que quieran ser nuestros primeros usuarios y participar en la evolución del sistema con sus ideas y sugerencias.',
                                        precio_regular_mensual: 83.33,
                                        precio_promocional_mensual: 83.33,
                                        precio_12_meses: 1000,
                                        ciclo_meses: 12,
                                        max_suscripciones: 5,
                                        cupos_restantes: 5,
                                        tiene_promocion: true,
                                        badge_promocion: '🔥 PRECIO EXCLUSIVO DE LANZAMIENTO',
                                        destacado: true,
                                        sucursales_incluidas: 1,
                                    },
                                    {
                                        id: 3,
                                        nombre: 'Plan Mensual',
                                        descripcion: 'Acceso total e ilimitado a todos los módulos operativos y sincronización en tiempo real.',
                                        precio_regular_mensual: 149,
                                        precio_promocional_mensual: 149,
                                        ciclo_meses: 1,
                                        tiene_promocion: false,
                                        destacado: false,
                                        sucursales_incluidas: 1,
                                        precio_sucursal_extra_mensual: 84.72,
                                    },
                                ];

                            const gridCols = activePlans.length === 1
                                ? 'max-w-xl mx-auto'
                                : activePlans.length === 2
                                    ? 'grid grid-cols-1 md:grid-cols-2 max-w-4xl mx-auto gap-8 items-stretch'
                                    : 'grid grid-cols-1 lg:grid-cols-3 max-w-6xl mx-auto gap-8 items-stretch';

                            return (
                                <div className={gridCols}>
                                    {activePlans.map((plan: any) => {
                                        const nameLower = (plan.nombre || '').toLowerCase();
                                        const isFree = Number(plan.ciclo_meses) === 0 || nameLower.includes('prueba') || (Number(plan.precio_regular_mensual) === 0 && Number(plan.precio_12_meses) === 0);
                                        const isAnnual = Number(plan.ciclo_meses) === 12;
                                        const isFeatured = Boolean(plan.destacado) || isAnnual;
                                        const cuposRestantes = plan.cupos_restantes !== undefined && plan.cupos_restantes !== null
                                            ? Number(plan.cupos_restantes)
                                            : (plan.max_suscripciones ? Number(plan.max_suscripciones) : null);
                                        const isSoldOut = cuposRestantes !== null && cuposRestantes <= 0;
                                        const precioAnual = Number(plan.precio_12_meses) > 0 ? Number(plan.precio_12_meses) : 1000;
                                        const precioMensualEquiv = isAnnual ? Math.ceil(precioAnual / 12) : Number(plan.precio_promocional_mensual || plan.precio_regular_mensual || 149);

                                        return (
                                            <div
                                                key={plan.id}
                                                className={`bg-white p-6 sm:p-8 rounded-3xl space-y-6 flex flex-col justify-between transition-all relative ${isFeatured
                                                    ? 'border-2 border-[#ff5a00] shadow-2xl transform lg:-translate-y-2'
                                                    : 'border border-slate-200 shadow-sm hover:shadow-xl'
                                                    }`}
                                            >
                                                {isFeatured && (
                                                    <div className="absolute -top-3.5 left-1/2 -translate-x-1/2 bg-gradient-to-r from-[#ff5a00] to-amber-500 text-white text-[11px] font-black uppercase tracking-wider px-4 py-1 rounded-full shadow-md shrink-0 whitespace-nowrap">
                                                        {plan.badge_promocion || __('🔥 PRECIO EXCLUSIVO DE LANZAMIENTO')}
                                                    </div>
                                                )}

                                                <div className="space-y-4 pt-2">
                                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                                        <span className={`inline-block px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wider ${isFree
                                                            ? 'bg-emerald-50 border border-emerald-200 text-emerald-700'
                                                            : 'bg-orange-50 border border-orange-200 text-[#ff5a00]'
                                                            }`}>
                                                            {isFree ? __('Sin Compromiso') : isAnnual ? __('1 Plan Anual') : __('Acceso Completo')}
                                                        </span>
                                                        {isAnnual && (
                                                            <span className="bg-emerald-50 text-emerald-700 text-[11px] font-extrabold px-2.5 py-1 rounded-full border border-emerald-200">
                                                                {__('🇲🇽 Promoción exclusiva para México')}
                                                            </span>
                                                        )}
                                                    </div>

                                                    <div>
                                                        <h3 className="text-2xl font-black text-[#08264e]">
                                                            {__(plan.nombre)}
                                                        </h3>
                                                        {plan.descripcion && (
                                                            <p className="text-xs sm:text-sm text-slate-600 mt-1.5 leading-relaxed">
                                                                {__(plan.descripcion)}
                                                            </p>
                                                        )}
                                                    </div>

                                                    {/* Precio */}
                                                    <div className="pt-1 space-y-3">
                                                        {isFree ? (
                                                            <div>
                                                                <span className="text-4xl font-black text-[#08264e] font-mono">$0</span>
                                                                <span className="text-xs font-extrabold text-slate-500 uppercase ml-1">MXN / 7 {__('Días')}</span>
                                                            </div>
                                                        ) : isAnnual ? (
                                                            <>
                                                                <p className="text-xs sm:text-sm font-extrabold text-[#ff5a00]">
                                                                    {`¡Solo $${precioAnual.toLocaleString('es-MX')} pesos mexicanos al año!`}
                                                                </p>

                                                                <div className="flex items-baseline gap-2">
                                                                    <span className="text-5xl font-black text-[#08264e] font-mono">
                                                                        ${precioAnual.toLocaleString('es-MX')}
                                                                    </span>
                                                                    <span className="text-xs font-extrabold text-slate-500 font-mono uppercase">
                                                                        MXN / {__('año')}
                                                                    </span>
                                                                </div>

                                                                <div className="bg-emerald-50/80 border border-emerald-200 rounded-xl p-3 text-xs font-bold text-emerald-800">
                                                                    {`💰 Equivale a menos de $${precioMensualEquiv} pesos al mes.`}
                                                                </div>

                                                                <p className="text-xs text-slate-700 bg-slate-50 border border-slate-200 p-3 rounded-xl leading-relaxed">
                                                                    {__('Lo mejor es que respetaremos tu tarifa anual')} <strong className="text-[#08264e]">{__('DE POR VIDA')}</strong>, {__('aunque el precio aumente para nuevos usuarios.')}
                                                                </p>
                                                            </>
                                                        ) : (
                                                            <>
                                                                <div className="flex items-baseline gap-1">
                                                                    <span className="text-5xl font-black text-[#08264e] font-mono">
                                                                        ${precioMensualEquiv.toLocaleString('es-MX')}
                                                                    </span>
                                                                    <span className="text-xs font-extrabold text-slate-500 font-mono uppercase">
                                                                        MXN / {__('mes')}
                                                                    </span>
                                                                </div>
                                                                <p className="text-[11px] text-slate-500 bg-slate-50 border border-slate-100 p-2.5 rounded-lg leading-relaxed">
                                                                    {__('Facturación mensual recurrente de')} <strong>${precioMensualEquiv} MXN/mes</strong>. {__('Cancela cuando quieras.')}
                                                                </p>
                                                            </>
                                                        )}
                                                    </div>

                                                    <ul className="space-y-2.5 text-xs text-slate-600 border-t border-slate-100 pt-4 font-medium">
                                                        <li className="flex items-center gap-2 font-semibold text-slate-800">
                                                            <Check className="w-4 h-4 text-emerald-600 shrink-0" />
                                                            <span>{__('Acceso Total al Sistema (Todos los módulos)')}</span>
                                                        </li>
                                                        <li className="flex items-center gap-2 font-semibold text-slate-800">
                                                            <Check className="w-4 h-4 text-emerald-600 shrink-0" />
                                                            <span>
                                                                {isAnnual
                                                                    ? `${__('Tarifa anual congelada de por vida')} ($${precioAnual.toLocaleString('es-MX')} MXN/${__('año')})`
                                                                    : `${plan.sucursales_incluidas ?? 1} ${__('Sucursal incluida')}`}
                                                            </span>
                                                        </li>
                                                        <li className="flex items-center gap-2 text-slate-700">
                                                            <Check className="w-4 h-4 text-emerald-600 shrink-0" />
                                                            <span>
                                                                {isAnnual
                                                                    ? __('Participación directa con tus ideas y sugerencias')
                                                                    : `${__('Sucursales adicionales:')} $${plan.precio_sucursal_extra_mensual ?? 84.72} MXN ($5 USD)/${__('mes')}`}
                                                            </span>
                                                        </li>
                                                        <li className="flex items-center gap-2">
                                                            <Check className="w-4 h-4 text-emerald-600 shrink-0" />
                                                            <span>{__('Soporte técnico y actualizaciones continuas')}</span>
                                                        </li>
                                                    </ul>

                                                    {cuposRestantes !== null && (
                                                        <div className={`border rounded-xl px-4 py-2.5 text-center ${isSoldOut ? 'bg-red-50 border-red-200' : 'bg-amber-50 border-amber-200'}`}>
                                                            <p className={`text-xs font-extrabold ${isSoldOut ? 'text-red-700' : 'text-amber-800'}`}>
                                                                {isSoldOut
                                                                    ? __('⚠️ Lugares agotados por el momento.')
                                                                    : `⚠️ Solo ${cuposRestantes} ${cuposRestantes === 1 ? 'lugar disponible' : 'lugares disponibles'}.`}
                                                            </p>
                                                        </div>
                                                    )}
                                                </div>

                                                {isSoldOut ? (
                                                    <span className="w-full py-3.5 px-4 rounded-xl text-xs font-extrabold text-center block mt-4 bg-slate-200 text-slate-500 cursor-not-allowed">
                                                        {__('Cupos Agotados')}
                                                    </span>
                                                ) : cartPlan?.id === plan.id ? (
                                                    <Link
                                                        href={`/register?plan_id=${plan.id}`}
                                                        className="w-full py-3.5 px-4 rounded-xl text-xs font-extrabold text-center transition-all inline-flex items-center justify-center gap-2 mt-4 bg-emerald-600 hover:bg-emerald-700 text-white shadow-lg shadow-emerald-500/25"
                                                    >
                                                        <Check className="w-4 h-4" />
                                                        {__('En tu carrito · Ir al Checkout')}
                                                    </Link>
                                                ) : (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleSelectPlanToCart(plan)}
                                                        className={`w-full py-3.5 px-4 rounded-xl text-xs font-extrabold text-center transition-all inline-flex items-center justify-center gap-2 mt-4 cursor-pointer ${isFeatured
                                                            ? 'bg-gradient-to-r from-[#ff5a00] to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white shadow-lg shadow-orange-500/25'
                                                            : 'bg-slate-100 hover:bg-slate-200 text-[#08264e]'
                                                            }`}
                                                    >
                                                        <ShoppingCart className="w-4 h-4" />
                                                        {__('Añadir al carrito')}
                                                    </button>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            );
                        })()}
                    </div>
                </section>

                {/* ─── SECCIÓN DE CASOS DE ÉXITO & TESTIMONIOS ────────────────────────────── */}
                <section id="testimonials" className="py-20 bg-gradient-to-b from-white to-slate-50 border-t border-slate-200">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-16">
                        {/* Encabezado */}
                        <div className="text-center space-y-4 max-w-3xl mx-auto">
                            <span className="inline-flex items-center gap-2 text-xs font-bold font-mono uppercase tracking-widest text-emerald-700 bg-emerald-50 border border-emerald-200 px-3.5 py-1.5 rounded-full shadow-sm">
                                <Star className="w-3.5 h-3.5 text-amber-500 fill-amber-500" />
                                {__('Casos de Éxito & Opiniones')}
                            </span>
                            <h2 className="text-3xl sm:text-5xl font-black text-[#08264e] tracking-tight leading-tight">
                                {__('Comercios que impulsan sus ventas con FixSale')}
                            </h2>
                            <p className="text-slate-600 text-base sm:text-lg">
                                {__('Conoce cómo emprendedores y negocios reales eliminaron descuadres de caja, agilizaron el cobro y optimizaron sus inventarios.')}
                            </p>
                        </div>

                        {/* Grid de Testimonios Dinámico desde Base de Datos */}
                        <div className="grid grid-cols-1 md:grid-cols-3 gap-8 items-stretch">
                            {((pageProps.testimonios && pageProps.testimonios.length > 0)
                                ? pageProps.testimonios
                                : [
                                    {
                                        nombre_cliente: 'Carlos Eduardo Mendoza',
                                        empresa_cargo: 'Gerente General - Mendoza Tech & Repuestos S.A.',
                                        ubicacion: 'Caracas, Venezuela',
                                        avatar: 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150&auto=format&fit=crop&q=80',
                                        comentario: __('Antes perdíamos hasta 2 horas diarias cuadrando la caja en dólares y bolívares al cierre del día. Con FixSale, la tasa BCV se actualiza sola y los cierres Z se realizan en 30 segundos.'),
                                        calificacion: 5,
                                        metrica_destacada: __('Ahorro de 12 hrs/semana en administración'),
                                    },
                                    {
                                        nombre_cliente: 'María Gabriela Rivas',
                                        empresa_cargo: 'Propietaria - Minimarket El Samán',
                                        ubicacion: 'Valencia, Venezuela',
                                        avatar: 'https://images.unsplash.com/photo-1580489944761-15a19d654956?w=150&auto=format&fit=crop&q=80',
                                        comentario: __('El punto de venta POS es ultrarrápido. Mis cajeros usan los atajos de teclado y la búsqueda por código de barras sin demoras. La auditoría de caja nos dio 100% de tranquilidad con el inventario.'),
                                        calificacion: 5,
                                        metrica_destacada: __('+35% velocidad en atención al cliente'),
                                    },
                                    {
                                        nombre_cliente: 'Alejandro Torres',
                                        empresa_cargo: 'Fundador - FixMobile Express',
                                        ubicacion: 'Barquisimeto, Venezuela',
                                        avatar: 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=150&auto=format&fit=crop&q=80',
                                        comentario: __('Gestionar el inventario, ventas a crédito y recibir las alertas de stock directamente en el sistema nos permitió expandir el negocio. El soporte técnico por WhatsApp responde inmediato.'),
                                        calificacion: 5,
                                        metrica_destacada: __('Expansión a 3 sucursales en 8 meses'),
                                    },
                                ]
                            ).map((item: any, idx: number) => (
                                <div
                                    key={item.id || idx}
                                    className="bg-white border border-slate-200 rounded-3xl p-8 shadow-lg hover:shadow-2xl transition-all flex flex-col justify-between space-y-6 relative group"
                                >
                                    <Quote className="w-10 h-10 text-slate-100 absolute top-6 right-6 transition-colors group-hover:text-orange-100 pointer-events-none" />

                                    <div className="space-y-4 relative z-10">
                                        {/* Estrellas */}
                                        <div className="flex items-center gap-1">
                                            {[...Array(item.calificacion || 5)].map((_, i) => (
                                                <Star key={i} className="w-4 h-4 text-amber-400 fill-amber-400" />
                                            ))}
                                        </div>

                                        {/* Texto Reseña */}
                                        <p className="text-slate-700 text-sm leading-relaxed italic">
                                            "{item.comentario}"
                                        </p>

                                        {/* Metric Pill */}
                                        {item.metrica_destacada && (
                                            <div className="inline-flex items-center gap-2 bg-emerald-50 border border-emerald-200 px-3 py-1 rounded-full text-emerald-800 text-[11px] font-bold">
                                                <TrendingUp className="w-3.5 h-3.5 text-emerald-600 shrink-0" />
                                                <span>{item.metrica_destacada}</span>
                                            </div>
                                        )}
                                    </div>

                                    {/* Perfil Autor */}
                                    <div className="flex items-center gap-3.5 border-t border-slate-100 pt-5 relative z-10">
                                        {item.avatar ? (
                                            <img
                                                src={item.avatar}
                                                alt={item.nombre_cliente}
                                                className="w-11 h-11 rounded-full object-cover border-2 border-[#ff5a00]/30 shadow-sm"
                                            />
                                        ) : (
                                            <div className="w-11 h-11 rounded-full bg-[#08264e] text-white flex items-center justify-center font-bold text-sm border-2 border-[#ff5a00]/30 shadow-sm">
                                                {item.nombre_cliente?.charAt(0) || 'U'}
                                            </div>
                                        )}
                                        <div>
                                            <h4 className="text-sm font-bold text-[#08264e] leading-snug">{item.nombre_cliente}</h4>
                                            {item.empresa_cargo && <p className="text-xs text-slate-500 font-medium">{item.empresa_cargo}</p>}
                                            {item.ubicacion && <span className="text-[10px] text-slate-400 font-mono block mt-0.5">{item.ubicacion}</span>}
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                </section>

                {/* ─── PREGUNTAS FRECUENTES (FAQ) ────────────────────────────────────────── */}
                <section id="faq" className="py-20 border-t border-slate-200 bg-white">
                    <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-12">
                        <div className="text-center space-y-3">
                            <h2 className="text-3xl font-black text-[#08264e]">{__('Preguntas Frecuentes')}</h2>
                            <p className="text-slate-600 text-sm font-medium">{__('Respuestas a las dudas más comunes sobre la plataforma')}</p>
                        </div>

                        <div className="space-y-4">
                            {[
                                {
                                    q: __('¿Cómo funciona la prueba gratuita de 7 días?'),
                                    a: __('Al registrarte obtienes acceso inmediato e ilimitado a todos los módulos del sistema durante 7 días continuos. No requieres ingresar tarjeta de crédito.'),
                                },
                                {
                                    q: __('¿Mis datos e inventario están completamente aislados de otras empresas?'),
                                    a: __('Sí. FixSale implementa una arquitectura Cloud Multi-Tenant con base de datos MySQL físicamente dedicada para cada empresa (fixsale_tenant_{id}). Tus clientes, ventas, inventario y registros contables nunca se comparten ni se mezclan con ningún otro negocio.'),
                                },
                                {
                                    q: __('¿Puedo manejar precios de mayoreo y descuentos promocionales en el Punto de Venta?'),
                                    a: __('Sí. Puedes configurar precio normal y precio de mayoreo en tus productos y alternarlos con 1 clic en caja. También puedes aplicar descuentos rápidos por porcentaje (%) o monto fijo ($) para promociones como Buen Fin, liquidaciones o clientes frecuentes.'),
                                },
                                {
                                    q: __('¿Cómo funciona el seguimiento de reparaciones por código QR y la aprobación online?'),
                                    a: __('Cada orden genera un código QR y enlace público sin contraseñas. Tu cliente consulta el avance, revisa el presupuesto y puede aprobarlo o rechazarlo con 1 clic; al instante recibirás una notificación en la barra superior de tu panel y la orden cambiará automáticamente de estado.'),
                                },
                                {
                                    q: __('¿Puedo personalizar los roles y permisos de mis colaboradores?'),
                                    a: __('Totalmente. El sistema cuenta con más de 100 permisos granulares clasificados por áreas de trabajo (Ventas/POS, Taller, Inventario, Caja, Finanzas, Administración). Puedes crear roles a medida como Técnicos, Cajeros, Recepcionistas o Vendedores asignando solo los módulos necesarios.'),
                                },
                                {
                                    q: __('¿Solo el usuario que abre la caja puede realizar el cierre?'),
                                    a: __('Sí. Por políticas de control y seguridad financiera, únicamente el usuario que realiza la apertura de la caja tiene los permisos para efectuar el Cierre Z de su turno.'),
                                },
                                {
                                    q: isVenezuela
                                        ? __('¿Cómo se consulta la Tasa Oficial del BCV?')
                                        : __('¿Cómo funciona la conversión de monedas?'),
                                    a: isVenezuela
                                        ? __('El sistema consulta en tiempo real la tasa oficial publicada por el Banco Central de Venezuela (BCV), permitiéndote cotizar y cobrar automáticamente en dólares y bolívares.')
                                        : __('Puedes configurar la moneda principal de tu país y utilizar tipos de cambio personalizados en tiempo real.'),
                                },
                                {
                                    q: __('¿Cómo se envían los mensajes por WhatsApp?'),
                                    a: __('El sistema incluye un motor de WhatsApp integrado con microservicio dedicado que puedes conectar escaneando un código QR. Permite enviar credenciales de acceso, comprobantes de compra, avisos de reparación y códigos OTP.'),
                                },
                                {
                                    q: __('¿FixSale incluye módulo de contabilidad y exportación fiscal en Excel?'),
                                    a: __('Sí. Incluye Plan de Cuentas por rubro, Libro Diario, Libro Mayor, Balance General, Estado de Resultados (P&L) y Libros Fiscales de Ventas y Compras con exportación a un único archivo Excel (.xlsx) profesional de 10 pestañas.'),
                                },
                            ].map((faq, idx) => (
                                <div
                                    key={idx}
                                    className="bg-slate-50 border border-slate-200 rounded-xl overflow-hidden transition-colors"
                                >
                                    <button
                                        onClick={() => toggleFaq(idx)}
                                        className="w-full p-5 text-left flex items-center justify-between font-bold text-sm text-[#08264e] hover:text-[#ff5a00] transition-colors"
                                    >
                                        <span>{faq.q}</span>
                                        <ChevronDown className={`w-4 h-4 transition-transform ${activeFaq === idx ? 'rotate-180 text-[#ff5a00]' : ''}`} />
                                    </button>
                                    {activeFaq === idx && (
                                        <div className="p-5 pt-0 text-xs text-slate-600 leading-relaxed border-t border-slate-200/60 pt-3">
                                            {faq.a}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    </div>
                </section>

                {/* ─── SECCIÓN CONTÁCTANOS (FORMULARIO CON SELECTOR DE PAÍS AGRUPADO Y ENVÍO A EMPRESA 1) ───── */}
                <section id="contact" className="py-20 bg-slate-100/70 border-t border-slate-200 relative overflow-hidden">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 relative z-10">
                        <div className="grid grid-cols-1 lg:grid-cols-12 gap-12 items-center">

                            {/* Columna Izquierda: Información de Asesoría */}
                            <div className="lg:col-span-5 space-y-6">
                                <div className="inline-flex items-center gap-2 bg-blue-50 border border-blue-200 px-3.5 py-1.5 rounded-full text-[#08264e] text-xs font-extrabold tracking-wide uppercase shadow-sm">
                                    <span className="w-2.5 h-2.5 rounded-full bg-[#ff5a00] animate-pulse" />
                                    {__('Atención e Informes')}
                                </div>

                                <h2 className="text-3xl sm:text-4xl font-black text-[#08264e] leading-tight">
                                    {__('¿Tienes dudas o necesitas asesoría personalizada?')}
                                </h2>

                                <p className="text-slate-600 text-sm leading-relaxed">
                                    {__('Escríbenos y un asesor especialista se comunicará contigo a la brevedad para brindarte toda la información y demostración que necesitas.')}
                                </p>

                                <div className="space-y-4 pt-2">
                                    <div className="flex items-start gap-4 p-4 rounded-xl bg-white border border-slate-200/80 shadow-sm">
                                        <div className="w-10 h-10 rounded-lg bg-blue-100 text-[#08264e] flex items-center justify-center shrink-0 font-bold">
                                            <MessageSquare className="w-5 h-5" />
                                        </div>
                                        <div>
                                            <h4 className="text-sm font-bold text-[#08264e]">{__('Respuesta Ultra-Rápida')}</h4>
                                            <p className="text-xs text-slate-500 mt-0.5">{__('Atención directa sobre planes, terminales POS e integración de tu negocio.')}</p>
                                        </div>
                                    </div>

                                    <div className="flex items-start gap-4 p-4 rounded-xl bg-white border border-slate-200/80 shadow-sm">
                                        <div className="w-10 h-10 rounded-lg bg-orange-100 text-[#ff5a00] flex items-center justify-center shrink-0 font-bold">
                                            <ShieldCheck className="w-5 h-5" />
                                        </div>
                                        <div>
                                            <h4 className="text-sm font-bold text-[#08264e]">{__('Demostración Guiada')}</h4>
                                            <p className="text-xs text-slate-500 mt-0.5">{__('Te asesoramos paso a paso en la configuración de divisas, caja y catálogo.')}</p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            {/* Columna Derecha: Formulario con Selector de País Agrupado */}
                            <div className="lg:col-span-7">
                                <div className="bg-white border border-slate-200 rounded-3xl p-6 sm:p-10 shadow-2xl space-y-6 relative">
                                    <div className="border-b border-slate-100 pb-4">
                                        <h3 className="text-xl font-bold text-[#08264e]">{__('Formulario de Contacto Directo')}</h3>
                                        <p className="text-xs text-slate-500 mt-1">{__('Ingresa tus datos para comunicarte directamente con nuestro equipo de atención.')}</p>
                                    </div>

                                    {submitFeedback && (
                                        <div
                                            className={`p-4 rounded-xl text-xs font-bold flex items-center gap-3 border ${submitFeedback.type === 'success'
                                                ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                : 'bg-rose-50 text-rose-800 border-rose-200'
                                                }`}
                                        >
                                            <CheckCircle2
                                                className={`w-5 h-5 shrink-0 ${submitFeedback.type === 'success' ? 'text-emerald-600' : 'text-rose-600'
                                                    }`}
                                            />
                                            <span>{submitFeedback.message}</span>
                                        </div>
                                    )}

                                    <form onSubmit={handleContactSubmit} className="space-y-4">
                                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                            {/* Nombre Completo */}
                                            <div className="space-y-1.5">
                                                <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider">
                                                    {__('Tu Nombre')} <span className="text-rose-500">*</span>
                                                </label>
                                                <div className="relative">
                                                    <User className="w-4 h-4 text-slate-400 absolute left-3.5 top-3.5" />
                                                    <input
                                                        type="text"
                                                        required
                                                        placeholder={__('Ej. Carlos Mendoza')}
                                                        value={contactForm.name}
                                                        onChange={(e) => setContactForm({ ...contactForm, name: e.target.value })}
                                                        className="w-full pl-10 pr-4 py-2.5 text-sm rounded-xl border border-slate-200 bg-slate-50/50 focus:bg-white focus:border-[#ff5a00] focus:ring-2 focus:ring-[#ff5a00]/20 transition-all outline-none"
                                                    />
                                                </div>
                                            </div>

                                            {/* Nombre del Negocio */}
                                            <div className="space-y-1.5">
                                                <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider">
                                                    {__('Nombre de tu Negocio')} <span className="text-rose-500">*</span>
                                                </label>
                                                <div className="relative">
                                                    <Building2 className="w-4 h-4 text-slate-400 absolute left-3.5 top-3.5" />
                                                    <input
                                                        type="text"
                                                        required
                                                        placeholder={__('Ej. Servitec Tech S.A.')}
                                                        value={contactForm.business}
                                                        onChange={(e) => setContactForm({ ...contactForm, business: e.target.value })}
                                                        className="w-full pl-10 pr-4 py-2.5 text-sm rounded-xl border border-slate-200 bg-slate-50/50 focus:bg-white focus:border-[#ff5a00] focus:ring-2 focus:ring-[#ff5a00]/20 transition-all outline-none"
                                                    />
                                                </div>
                                            </div>
                                        </div>

                                        {/* Teléfono de Contacto con Selector de País Agrupado */}
                                        <div className="space-y-1.5">
                                            <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider">
                                                {__('Teléfono de Contacto')} <span className="text-rose-500">*</span>
                                            </label>
                                            <div className="flex rounded-xl border border-slate-200 bg-slate-50/50 focus-within:bg-white focus-within:border-[#ff5a00] focus-within:ring-2 focus-within:ring-[#ff5a00]/20 transition-all overflow-hidden">
                                                {/* Selector de País */}
                                                <select
                                                    value={contactForm.countryDial}
                                                    onChange={(e) => setContactForm({ ...contactForm, countryDial: e.target.value })}
                                                    className="bg-slate-100 border-r border-slate-200 text-slate-800 text-xs font-bold px-3 py-2.5 outline-none cursor-pointer hover:bg-slate-200/70 transition-colors shrink-0"
                                                >
                                                    {countryOptions.map((c) => (
                                                        <option key={c.code} value={c.dialCode}>
                                                            {c.flag} {c.code} ({c.dialCode})
                                                        </option>
                                                    ))}
                                                </select>

                                                {/* Input de Teléfono */}
                                                <div className="relative flex-1">
                                                    <Phone className="w-4 h-4 text-slate-400 absolute left-3.5 top-3.5" />
                                                    <input
                                                        type="tel"
                                                        required
                                                        placeholder={__('412 1234567')}
                                                        value={contactForm.phone}
                                                        onChange={(e) => setContactForm({ ...contactForm, phone: e.target.value })}
                                                        className="w-full pl-10 pr-4 py-2.5 text-sm bg-transparent outline-none text-slate-800 font-medium"
                                                    />
                                                </div>
                                            </div>
                                        </div>

                                        {/* Mensaje o Consulta */}
                                        <div className="space-y-1.5">
                                            <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider">
                                                {__('¿En qué podemos ayudarte?')}
                                            </label>
                                            <textarea
                                                rows={3}
                                                placeholder={__('Escribe tu mensaje o consulta aquí...')}
                                                value={contactForm.message}
                                                onChange={(e) => setContactForm({ ...contactForm, message: e.target.value })}
                                                className="w-full p-3 text-sm rounded-xl border border-slate-200 bg-slate-50/50 focus:bg-white focus:border-[#ff5a00] focus:ring-2 focus:ring-[#ff5a00]/20 transition-all outline-none resize-none"
                                            />
                                        </div>

                                        {/* Botón Principal de Enviar Mensaje */}
                                        <button
                                            type="submit"
                                            disabled={isSubmitting}
                                            className="w-full py-4 px-6 bg-gradient-to-r from-[#08264e] to-[#0b3368] hover:from-[#0b3368] hover:to-[#08264e] disabled:opacity-60 text-white font-extrabold rounded-2xl shadow-lg shadow-[#08264e]/20 transition-all flex items-center justify-center gap-3 text-base group cursor-pointer"
                                        >
                                            {isSubmitting ? (
                                                <>
                                                    <Loader2 className="w-5 h-5 animate-spin text-[#ff5a00]" />
                                                    <span>{__('Enviando mensaje...')}</span>
                                                </>
                                            ) : (
                                                <>
                                                    <Send className="w-5 h-5 transition-transform group-hover:translate-x-1 text-[#ff5a00]" />
                                                    <span>{__('Enviar Mensaje')}</span>
                                                </>
                                            )}
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                {/* ─── FOOTER MEJORADO Y COMPLETO ────────────────────────────────────────── */}
                <footer className="border-t border-slate-200 bg-white pt-16 pb-12">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-12">
                        {/* Grid Principal del Footer */}
                        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-8 lg:gap-12">
                            {/* Columna 1: Brand Info & Logo */}
                            <div className="lg:col-span-2 space-y-4">
                                <Link href="/" className="inline-block">
                                    <img
                                        src="/image/logo/5.png"
                                        alt="FixSale Logo"
                                        className="h-12 w-auto object-contain"
                                    />
                                </Link>
                                <p className="text-xs text-slate-600 leading-relaxed max-w-sm">
                                    {__('FixSale es el ecosistema inteligente de Punto de Venta, control de caja con auditoría estricta, conversión BCV en tiempo real y automatización por WhatsApp para comercios.')}
                                </p>
                                <div className="flex items-center gap-2 text-xs font-mono text-emerald-700 bg-emerald-50 border border-emerald-200 px-3 py-1.5 rounded-full w-fit font-bold">
                                    <span className="w-2 h-2 rounded-full bg-emerald-500 animate-pulse" />
                                    <span>{__('Sistema Operativo & Online 99.9%')}</span>
                                </div>
                            </div>

                            {/* Columna 2: Plataforma & Módulos */}
                            <div className="space-y-3">
                                <h4 className="text-xs font-black text-[#08264e] uppercase tracking-wider font-mono">
                                    {__('Módulos')}
                                </h4>
                                <ul className="space-y-2 text-xs font-medium text-slate-600">
                                    <li><a href="#pos-showcase" className="hover:text-[#ff5a00] transition-colors">{__('Punto de Venta (POS) Pro')}</a></li>
                                    <li><a href="#recepcion" className="hover:text-[#ff5a00] transition-colors">{__('Recepción de Equipos & QR')}</a></li>
                                    <li><a href="#automatizacion" className="hover:text-[#ff5a00] transition-colors">{__('Automatización & Notificaciones')}</a></li>
                                    <li><a href="#features" className="hover:text-[#ff5a00] transition-colors">{__('Contabilidad, Caja & Módulos')}</a></li>
                                </ul>
                            </div>

                            {/* Columna 3: Navegación Rápida */}
                            <div className="space-y-3">
                                <h4 className="text-xs font-black text-[#08264e] uppercase tracking-wider font-mono">
                                    {__('Navegación')}
                                </h4>
                                <ul className="space-y-2 text-xs font-medium text-slate-600">
                                    <li><a href="#hero" className="hover:text-[#ff5a00] transition-colors">{__('Inicio')}</a></li>
                                    <li><a href="#pricing" className="hover:text-[#ff5a00] transition-colors">{__('Planes & Precios')}</a></li>
                                    <li><a href="#faq" className="hover:text-[#ff5a00] transition-colors">{__('Preguntas Frecuentes')}</a></li>
                                    <li><a href="#contact" className="hover:text-[#ff5a00] transition-colors">{__('Contacto Directo')}</a></li>
                                </ul>
                            </div>

                            {/* Columna 4: Accesos & Cuenta */}
                            <div className="space-y-3">
                                <h4 className="text-xs font-black text-[#08264e] uppercase tracking-wider font-mono">
                                    {__('Acceso')}
                                </h4>
                                <div className="space-y-2.5">
                                    <Link
                                        href="/login"
                                        className="block text-center py-2 px-4 bg-slate-100 hover:bg-slate-200 text-[#08264e] font-bold text-xs rounded-xl transition-colors"
                                    >
                                        {__('Iniciar Sesión')}
                                    </Link>
                                    <Link
                                        href="/register"
                                        className="block text-center py-2 px-4 bg-[#ff5a00] hover:bg-orange-600 text-white font-extrabold text-xs rounded-xl shadow-md shadow-orange-500/20 transition-all"
                                    >
                                        {__('Prueba Gratis 7 Días')}
                                    </Link>
                                </div>
                            </div>
                        </div>

                        {/* Barra Inferior del Footer */}
                        <div className="border-t border-slate-200 pt-8 flex flex-col sm:flex-row items-center justify-between gap-4 text-xs text-slate-500 font-medium">
                            <p>© {new Date().getFullYear()} FixSale POS. {__('Todos los derechos reservados.')}</p>
                            <div className="flex items-center gap-6">
                                <span className="hover:text-slate-800 transition-colors cursor-pointer">{__('Privacidad')}</span>
                                <span>•</span>
                                <span className="hover:text-slate-800 transition-colors cursor-pointer">{__('Términos del Servicio')}</span>
                                <span>•</span>
                                <span className="hover:text-slate-800 transition-colors cursor-pointer">{__('Seguridad 256-bit SSL')}</span>
                            </div>
                        </div>
                    </div>
                </footer>
            </div>
        </>
    );
}
