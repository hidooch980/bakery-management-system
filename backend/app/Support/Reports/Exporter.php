<?php

namespace App\Support\Reports;

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * خروجی اکسل و PDF از همان سندی که صفحه نشان می‌دهد.
 *
 * اکسل عدد خام دارد (مبلغ به واحد نمایش، مثلاً ریال) تا جمع‌پذیر باشد؛
 * PDF همان HTMLِ چاپ است با قلم وزیرمتن، راست‌به‌چپ.
 */
final class Exporter
{
    public static function filename(array $doc, string $ext): string
    {
        return $doc['key'].'-'.$doc['period']['from'].'-'.$doc['period']['to'].'.'.$ext;
    }

    /** @return string مسیر فایل موقت xlsx */
    public static function xlsx(array $doc): string
    {
        $path = tempnam(sys_get_temp_dir(), 'report').'.xlsx';
        $options = new Options;
        $writer = new Writer($options);
        $writer->openToFile($path);
        $bold = (new Style)->setFontBold();

        $sheet = $writer->getCurrentSheet();
        $sheet->setName('خلاصه');
        $sheet->setSheetView((new SheetView)->setRightToLeft(true));
        $writer->addRow(Row::fromValues([$doc['title']], $bold));
        $writer->addRow(Row::fromValues([$doc['period']['label']]));
        if ($doc['previous']) {
            $writer->addRow(Row::fromValues(['مقایسه با: '.$doc['previous']['label']]));
        }
        $writer->addRow(Row::fromValues(['مبالغ به '.$doc['currency']]));
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues(['شاخص', 'مقدار', 'تغییر', 'توضیح'], $bold));
        foreach ($doc['kpis'] as $k) {
            $writer->addRow(Row::fromValues([$k['label'], $k['value'], $k['change']['text'] ?? '', $k['note'] ?? '']));
        }
        foreach ($doc['notes'] as $n) {
            $writer->addRow(Row::fromValues([$n['text']]));
        }

        $used = [];
        foreach ($doc['sections'] as $i => $section) {
            if ($section['columns'] === []) {
                continue;
            }
            $name = self::sheetName($section['title'], $i, $used);
            $sheet = $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($name);
            $sheet->setSheetView((new SheetView)->setRightToLeft(true));
            $writer->addRow(Row::fromValues([$section['title']], $bold));
            if ($section['note']) {
                $writer->addRow(Row::fromValues([$section['note']]));
            }
            $writer->addRow(Row::fromValues($section['columns'], $bold));
            foreach ($section['rows'] as $row) {
                $writer->addRow(Row::fromValues(array_map(fn ($c) => $c['raw'] ?? $c['text'], $row)));
            }
            if ($section['foot']) {
                $writer->addRow(Row::fromValues(array_map(fn ($c) => $c['raw'] ?? $c['text'], $section['foot']), $bold));
            }
        }

        $writer->close();

        return $path;
    }

    public static function pdf(array $doc): string
    {
        $fonts = (new FontVariables)->getDefaults();
        $dirs = (new ConfigVariables)->getDefaults()['fontDir'];
        $tmp = storage_path('framework/cache/mpdf');
        if (! is_dir($tmp)) {
            @mkdir($tmp, 0775, true);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'tempDir' => $tmp,
            'directionality' => 'rtl',
            'autoScriptToLang' => true,
            'autoLangToFont' => false,
            'fontDir' => array_merge($dirs, [resource_path('fonts/vazirmatn')]),
            'fontdata' => $fonts['fontdata'] + [
                'vazirmatn' => ['R' => 'Vazirmatn-Regular.ttf', 'B' => 'Vazirmatn-Bold.ttf', 'useOTL' => 0xFF, 'useKashida' => 75],
            ],
            'default_font' => 'vazirmatn',
            'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 12,
        ]);
        $mpdf->SetTitle($doc['title'].' — '.$doc['period']['label']);
        $mpdf->SetFooter('{PAGENO} / {nbpg}');
        $mpdf->WriteHTML(view('reports.document', ['doc' => $doc, 'forPdf' => true])->render());

        return $mpdf->Output('', 'S');
    }

    private static function sheetName(string $title, int $i, array &$used): string
    {
        $name = mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/u', '', $title), 0, 28) ?: 'بخش '.($i + 1);
        while (in_array($name, $used, true)) {
            $name = mb_substr($name, 0, 25).' '.Fa::digits((string) ($i + 1));
        }
        $used[] = $name;

        return $name;
    }
}
