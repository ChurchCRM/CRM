<?php

namespace ChurchCRM\Service\Export;

use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Utils\PdfFilename;

final class ExportFiles
{
    /**
     * @param list<mixed> $headers
     * @param iterable<mixed> $rows
     */
    public static function csv(array $headers, iterable $rows, string $filename, string $charset = 'UTF-8'): ExportArtifact
    {
        $exporter = new CsvExporter($charset);
        $exporter->insertHeaders($headers);
        $exporter->insertRows($rows);

        return new ExportArtifact($exporter->getContent(), $filename, 'text/csv; charset=' . $charset);
    }

    public static function pdf(string $bytes, string $label): ExportArtifact
    {
        return new ExportArtifact($bytes, PdfFilename::create($label), 'application/pdf');
    }
}
