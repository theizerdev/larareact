<?php

namespace App\Services\CrmInbox;

use App\Models\Empresa;
use App\Models\OrdenReparacion;
use App\Models\Sale;
use App\Models\Sucursal;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CrmDocumentPdfService
{
    /**
     * Genera y guarda en storage el PDF de una Orden de Reparación para enviarlo por CRMInbox.
     *
     * @return array{path: string, filename: string, caption: string}
     */
    public function generateRepairOrderPdf(OrdenReparacion $orden): array
    {
        $relations = ['empresa.pais', 'sucursal', 'cliente', 'tecnico'];
        if (Schema::hasTable('marcas')) {
            $relations[] = 'marca';
        } else {
            $orden->setRelation('marca', null);
        }
        if (Schema::hasTable('modelos')) {
            $relations[] = 'modelo';
        } else {
            $orden->setRelation('modelo', null);
        }
        if (Schema::hasTable('orden_reparacion_items')) {
            $relations[] = 'items.producto';
            $relations[] = 'items.servicio';
        } else {
            $orden->setRelation('items', collect());
        }
        if (Schema::hasTable('orden_reparacion_fotos')) {
            $relations[] = 'fotos';
        } else {
            $orden->setRelation('fotos', collect());
        }

        try {
            $orden->loadMissing($relations);
        } catch (\Throwable) {
            // Relaciones opcionales en entornos mínimos de prueba
        }

        $empresa = $orden->empresa ?? Empresa::with('pais')->find($orden->empresa_id);
        $sucursal = $orden->sucursal
            ?? ($orden->sucursal_id ? Sucursal::withoutGlobalScopes()->find($orden->sucursal_id) : null)
            ?? Sucursal::withoutGlobalScopes()->where('empresa_id', $orden->empresa_id)->first();
        $currencySymbol = $empresa?->pais?->simbolo_moneda ?: '$';

        $html = view('pdf.reparacion_reporte', [
            'orden' => $orden,
            'empresa' => $empresa,
            'sucursal' => $sucursal,
            'currencySymbol' => $currencySymbol,
            'isPdf' => true,
        ])->render();

        $pdfBytes = $this->renderHtmlToPdf($html);
        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $orden->numero_orden) ?: ('ORD_' . $orden->id);
        $filename = "Orden_{$safeCode}.pdf";
        $relativePath = "crm-inbox/{$orden->empresa_id}/docs/" . date('Ymd_His') . '_' . Str::random(6) . "_{$filename}";

        Storage::disk('public')->put($relativePath, $pdfBytes);

        $estados = OrdenReparacion::getEstados();
        $estadoLabel = $estados[$orden->estado_orden]['title'] ?? $orden->estado_orden;
        $equipo = trim(($orden->tipo_dispositivo ?? '') . ' ' . ($orden->marca_nombre ?? '') . ' ' . ($orden->modelo_nombre ?? ''));

        $caption = "📄 Comprobante de Orden *#{$orden->numero_orden}*"
            . ($equipo !== '' ? " ({$equipo})" : '')
            . " · Estado: *{$estadoLabel}*";

        return [
            'path' => $relativePath,
            'filename' => $filename,
            'caption' => $caption,
        ];
    }

    /**
     * Genera y guarda en storage el PDF de un Comprobante de Venta POS para enviarlo por CRMInbox.
     *
     * @return array{path: string, filename: string, caption: string}
     */
    public function generateSaleReceiptPdf(Sale $sale): array
    {
        try {
            $relations = ['empresa.pais', 'sucursal', 'cliente', 'user'];
            if (Schema::hasTable('sale_items')) {
                $relations[] = 'items';
            }
            $sale->loadMissing($relations);
        } catch (\Throwable) {
            // Relaciones opcionales
        }

        $empresa = $sale->empresa ?? Empresa::with('pais')->find($sale->empresa_id);
        $sucursal = $sale->sucursal
            ?? ($sale->sucursal_id ? Sucursal::withoutGlobalScopes()->find($sale->sucursal_id) : null)
            ?? Sucursal::withoutGlobalScopes()->where('empresa_id', $sale->empresa_id)->first();
        $currencySymbol = $empresa?->pais?->simbolo_moneda ?: '$';

        $html = view('pdf.venta_comprobante', [
            'sale' => $sale,
            'empresa' => $empresa,
            'sucursal' => $sucursal,
            'currencySymbol' => $currencySymbol,
        ])->render();

        $pdfBytes = $this->renderHtmlToPdf($html);
        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $sale->codigo_ticket) ?: ('VTA_' . $sale->id);
        $filename = "Comprobante_{$safeCode}.pdf";
        $relativePath = "crm-inbox/{$sale->empresa_id}/docs/" . date('Ymd_His') . '_' . Str::random(6) . "_{$filename}";

        Storage::disk('public')->put($relativePath, $pdfBytes);

        $caption = "🧾 Comprobante de venta *{$sale->codigo_ticket}* por *{$currencySymbol}" . number_format((float) $sale->total, 2) . '*';
        if ($sale->es_credito && (float) $sale->saldo_credito > 0) {
            $caption .= " (Saldo pendiente: {$currencySymbol}" . number_format((float) $sale->saldo_credito, 2) . ')';
        }

        return [
            'path' => $relativePath,
            'filename' => $filename,
            'caption' => $caption,
        ];
    }

    private function renderHtmlToPdf(string $html): string
    {
        $options = new Options();
        $options->set('defaultFont', 'Helvetica');
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output() ?: '';
    }
}
