<?php

namespace Fleetbase\FleetOps\Support;

use Barryvdh\DomPDF\Facade\Pdf;

class LabelPdf
{
    /**
     * Create a PDF instance for FleetOps labels with UTF-8 and embedded-font
     * options applied consistently across order, waypoint, and entity labels.
     */
    public static function fromHtml(string $html)
    {
        $pdf = Pdf::loadHTML($html, 'UTF-8');

        if (method_exists($pdf, 'setOptions')) {
            $pdf->setOptions(static::options());
        }

        if (method_exists($pdf, 'getDomPDF')) {
            $dompdf = $pdf->getDomPDF();
            foreach (static::dompdfOptions() as $key => $value) {
                if (method_exists($dompdf, 'set_option')) {
                    $dompdf->set_option($key, $value);
                }
            }
        }

        return $pdf;
    }

    /**
     * One file of several labels, a label a page.
     *
     * @param string[] $labels each a whole HTML document
     */
    public static function fromLabels(array $labels)
    {
        $styles = [];
        $pages  = [];
        foreach (array_values($labels) as $index => $html) {
            preg_match_all('/<style[^>]*>.*?<\/style>/is', $html, $found);
            $styles  = [...$styles, ...$found[0]];
            $body    = preg_match('/<body[^>]*>(.*)<\/body>/is', $html, $inner) ? $inner[1] : $html;
            $pages[] = '<div style="' . ($index ? 'page-break-before: always;' : '') . '">' . $body . '</div>';
        }

        return static::fromHtml('<html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />' . implode('', array_unique($styles)) . '</head><body>' . implode('', $pages) . '</body></html>');
    }

    public static function options(): array
    {
        return [
            'defaultFont'             => 'DejaVu Sans',
            'isHtml5ParserEnabled'    => true,
            'isFontSubsettingEnabled' => true,
            'isRemoteEnabled'         => false,
        ];
    }

    public static function dompdfOptions(): array
    {
        return [
            'defaultFont'             => 'DejaVu Sans',
            'isHtml5ParserEnabled'    => true,
            'isFontSubsettingEnabled' => true,
            'isRemoteEnabled'         => false,
        ];
    }
}
