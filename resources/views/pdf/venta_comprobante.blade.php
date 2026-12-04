<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Comprobante de Venta - {{ $sale->codigo_ticket }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 14mm 14mm 16mm 14mm;
        }
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
        }
        body {
            color: #0f172a;
            font-size: 11px;
            line-height: 1.45;
            background: #ffffff;
        }
        .accent {
            height: 4px;
            background: #059669;
            margin-bottom: 14px;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
            border-bottom: 2px solid #e2e8f0;
            padding-bottom: 12px;
        }
        .header-table td {
            vertical-align: top;
            padding-bottom: 10px;
        }
        .company-name {
            font-size: 18px;
            font-weight: 800;
            color: #0f172a;
            text-transform: uppercase;
        }
        .company-sub {
            font-size: 11px;
            font-weight: 700;
            color: #059669;
            margin-top: 2px;
        }
        .company-meta {
            font-size: 9.5px;
            color: #475569;
            margin-top: 4px;
        }
        .doc-card {
            background: #f8fafc;
            border: 1.5px solid #0f172a;
            border-radius: 6px;
            padding: 10px 14px;
            text-align: right;
        }
        .doc-label {
            font-size: 9px;
            font-weight: 700;
            color: #475569;
            text-transform: uppercase;
            letter-spacing: 0.6px;
        }
        .doc-number {
            font-size: 15px;
            font-weight: 800;
            color: #0f172a;
            margin-top: 2px;
        }
        .doc-date {
            font-size: 9.5px;
            color: #475569;
            margin-top: 3px;
        }
        .info-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        .info-grid td {
            width: 50%;
            vertical-align: top;
            padding: 10px 12px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
        }
        .section-title {
            font-size: 9px;
            font-weight: 800;
            color: #475569;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 5px;
        }
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        .items-table th {
            background: #0f172a;
            color: #ffffff;
            text-align: left;
            padding: 7px 9px;
            font-size: 9.5px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .items-table th.num,
        .items-table td.num {
            text-align: right;
        }
        .items-table td {
            padding: 8px 9px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 10.5px;
        }
        .totals-wrap {
            width: 100%;
            border-collapse: collapse;
        }
        .totals-wrap td.spacer {
            width: 56%;
            vertical-align: top;
            padding-right: 14px;
        }
        .totals-wrap td.box {
            width: 44%;
            vertical-align: top;
        }
        .totals-table {
            width: 100%;
            border-collapse: collapse;
            border: 1px solid #e2e8f0;
        }
        .totals-table td {
            padding: 6px 10px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 10.5px;
        }
        .totals-table td.val {
            text-align: right;
            font-weight: 700;
        }
        .totals-table tr.grand td {
            background: #059669;
            color: #ffffff;
            font-size: 12.5px;
            font-weight: 800;
            border-bottom: none;
        }
        .credit-box {
            margin-top: 10px;
            padding: 8px 10px;
            background: #fffbeb;
            border: 1px solid #f59e0b;
            border-radius: 5px;
            color: #92400e;
            font-size: 10px;
        }
        .notes-box {
            padding: 9px 12px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 5px;
            font-size: 10px;
            color: #334155;
        }
        .footer {
            margin-top: 26px;
            padding-top: 10px;
            border-top: 1px solid #e2e8f0;
            text-align: center;
            font-size: 9.5px;
            color: #64748b;
        }
    </style>
</head>
<body>
    <div class="accent"></div>

    <table class="header-table">
        <tr>
            <td style="width: 62%;">
                <div class="company-name">{{ $empresa?->nombre_comercial ?: ($empresa?->razon_social ?: config('app.name', 'FixSale')) }}</div>
                @if($sucursal?->nombre)
                    <div class="company-sub">{{ $sucursal->nombre }}</div>
                @endif
                <div class="company-meta">
                    @if($empresa?->documento)
                        <div>ID Fiscal: {{ $empresa->documento }}</div>
                    @endif
                    @if($sucursal?->direccion || $empresa?->direccion)
                        <div>Dirección: {{ $sucursal?->direccion ?: $empresa?->direccion }}</div>
                    @endif
                    @if($sucursal?->telefono || $empresa?->telefono)
                        <div>Teléfono: {{ $sucursal?->telefono ?: $empresa?->telefono }}</div>
                    @endif
                </div>
            </td>
            <td style="width: 38%;">
                <div class="doc-card">
                    <div class="doc-label">Comprobante de Venta</div>
                    <div class="doc-number">{{ $sale->codigo_ticket }}</div>
                    <div class="doc-date">Fecha: {{ $sale->created_at?->format('d/m/Y H:i') }}</div>
                    <div class="doc-date">Estado: {{ ucfirst((string) ($sale->estado ?: 'completada')) }}</div>
                </div>
            </td>
        </tr>
    </table>

    <table class="info-grid">
        <tr>
            <td>
                <div class="section-title">Datos del Cliente</div>
                <div><strong>{{ $sale->cliente?->nombre ?: ($sale->cliente_nombre ?: 'Cliente General') }}</strong></div>
                @if($sale->cliente?->telefono)
                    <div>Tel: {{ $sale->cliente->telefono }}</div>
                @endif
                @if($sale->cliente?->email)
                    <div>Email: {{ $sale->cliente->email }}</div>
                @endif
            </td>
            <td>
                <div class="section-title">Detalles de Pago</div>
                <div>Método: <strong>{{ ucfirst(str_replace('_', ' ', (string) ($sale->metodo_pago ?: 'Efectivo'))) }}</strong></div>
                <div>Modalidad: <strong>{{ $sale->es_credito ? 'Venta a Crédito' : 'Contado' }}</strong></div>
                @if($sale->user?->name)
                    <div>Atendido por: {{ $sale->user->name }}</div>
                @endif
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 52%;">Descripción</th>
                <th class="num" style="width: 12%;">Cant.</th>
                <th class="num" style="width: 18%;">P. Unitario</th>
                <th class="num" style="width: 18%;">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @forelse($sale->items as $item)
                <tr>
                    <td>{{ $item->nombre }}</td>
                    <td class="num">{{ $item->cantidad }}</td>
                    <td class="num">{{ $currencySymbol }}{{ number_format((float) $item->precio_unitario, 2) }}</td>
                    <td class="num">{{ $currencySymbol }}{{ number_format((float) $item->subtotal, 2) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="4" style="text-align: center; color: #64748b;">Detalle de venta registrado en caja</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <table class="totals-wrap">
        <tr>
            <td class="spacer">
                @if($sale->notas)
                    <div class="notes-box">
                        <div class="section-title">Observaciones</div>
                        <div>{{ $sale->notas }}</div>
                    </div>
                @endif
                @if($sale->es_credito && (float) $sale->saldo_credito > 0)
                    <div class="credit-box">
                        <strong>Saldo pendiente de crédito:</strong>
                        {{ $currencySymbol }}{{ number_format((float) $sale->saldo_credito, 2) }}
                    </div>
                @endif
            </td>
            <td class="box">
                <table class="totals-table">
                    <tr>
                        <td>Subtotal</td>
                        <td class="val">{{ $currencySymbol }}{{ number_format((float) ($sale->subtotal ?: $sale->total), 2) }}</td>
                    </tr>
                    @if((float) $sale->descuento > 0)
                        <tr>
                            <td>Descuento</td>
                            <td class="val">-{{ $currencySymbol }}{{ number_format((float) $sale->descuento, 2) }}</td>
                        </tr>
                    @endif
                    @if((float) $sale->impuesto > 0)
                        <tr>
                            <td>Impuesto</td>
                            <td class="val">{{ $currencySymbol }}{{ number_format((float) $sale->impuesto, 2) }}</td>
                        </tr>
                    @endif
                    <tr class="grand">
                        <td>TOTAL</td>
                        <td class="val">{{ $currencySymbol }}{{ number_format((float) $sale->total, 2) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="footer">
        Gracias por su preferencia · Documento generado automáticamente por {{ $empresa?->nombre_comercial ?: config('app.name', 'FixSale') }}.
    </div>
</body>
</html>
