<?php

namespace PortalNFSe;

use DateTimeImmutable;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

defined('ABSPATH') || exit;

final class Planilha
{
    public const MAX_LINHAS = 500;
    public const MAX_BYTES = 5 * 1024 * 1024;
    private const XML_MAX = 8 * 1024 * 1024;

    public static function carregar(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $size = filesize($path);
        if (!$size || $size > self::MAX_BYTES) {
            throw new RuntimeException('Envie um arquivo CSV ou XLSX de até 5 MB.');
        }
        return match ($ext) {
            'xlsx' => self::xlsx($path),
            'csv' => self::csv($path),
            default => throw new RuntimeException('Formato inválido. Use XLSX ou CSV.'),
        };
    }

    private static function csv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if (!$handle) {
            throw new RuntimeException('Não foi possível ler o CSV.');
        }
        try {
            $sample = (string) fgets($handle, 32768);
            $delimiter = substr_count($sample, ';') > substr_count($sample, ',') ? ';' : ',';
            rewind($handle);
            $rows = [];
            for ($line = 1; ($cells = fgetcsv($handle, 32768, $delimiter, '"', '')) !== false; $line++) {
                if (count($cells) > count(Movimento::CAMPOS)) {
                    throw new RuntimeException('Colunas extras no CSV, linha ' . $line . '. Se o separador for vírgula, coloque valores com vírgula entre aspas.');
                }
                $values = [];
                foreach ($cells as $cell) {
                    $cell = (string) $cell;
                    if (!preg_match('//u', $cell) && function_exists('iconv')) {
                        $cell = (string) iconv('Windows-1252', 'UTF-8', $cell);
                    }
                    $values[] = $cell;
                }
                if (array_filter($values, static fn($value) => trim($value) !== '')) {
                    $rows[$line] = $values;
                    self::limite($rows);
                }
            }
            return self::mapear($rows, false);
        } finally {
            fclose($handle);
        }
    }

    private static function xlsx(string $path): array
    {
        if (!class_exists(ZipArchive::class) || !function_exists('simplexml_load_string')) {
            throw new RuntimeException('XLSX requer as extensões Zip e SimpleXML. Você também pode importar como CSV UTF-8.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Não foi possível abrir o XLSX. Exporte a planilha novamente.');
        }
        try {
            $book = self::xml($zip, 'xl/workbook.xml');
            $relationships = self::xml($zip, 'xl/_rels/workbook.xml.rels');
            $first = $book->sheets->sheet[0];
            $rid = $first ? (string) $first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] : '';
            $sheetPath = '';
            foreach ($relationships->Relationship as $rel) {
                if ($rid !== '' && (string) $rel['Id'] === $rid && empty($rel['TargetMode']) && str_ends_with((string) $rel['Type'], '/worksheet')) {
                    $target = (string) $rel['Target'];
                    $sheetPath = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
                    break;
                }
            }
            if (!preg_match('~^xl/worksheets/[A-Za-z0-9_.-]+\.xml$~D', $sheetPath)) {
                throw new RuntimeException('Não foi possível localizar a primeira aba de dados do XLSX.');
            }
            $sheet = self::xml($zip, $sheetPath);
            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach (self::xml($zip, 'xl/sharedStrings.xml')->si as $item) {
                    $strings[] = self::stringXml($item);
                }
            }
            $rows = [];
            $previousLine = 0;
            foreach ($sheet->sheetData->row as $row) {
                $line = isset($row['r']) ? (int) $row['r'] : $previousLine + 1;
                if ($line <= $previousLine || $line > 1048576) {
                    throw new RuntimeException('O XLSX contém numeração de linhas inválida.');
                }
                $previousLine = $line;
                $values = [];
                foreach ($row->c as $cell) {
                    if (isset($cell->f)) {
                        throw new RuntimeException('Linha ' . $line . ': substitua as fórmulas pelos valores antes de importar.');
                    }
                    $type = (string) $cell['t'];
                    $value = (string) $cell->v;
                    if ($type === 's') {
                        if (!ctype_digit($value) || !isset($strings[(int) $value])) {
                            throw new RuntimeException('Linha ' . $line . ': célula de texto inválida.');
                        }
                        $value = $strings[(int) $value];
                    } elseif ($type === 'inlineStr') {
                        $value = self::stringXml($cell->is);
                    } elseif ($type === 'e') {
                        throw new RuntimeException('Linha ' . $line . ': resolva o erro de célula no Excel.');
                    }
                    if (trim($value) === '') {
                        continue;
                    }
                    $column = self::coluna((string) $cell['r']);
                    if ($column >= count(Movimento::CAMPOS) || isset($values[$column])) {
                        throw new RuntimeException('Linha ' . $line . ': há colunas extras ou inválidas.');
                    }
                    $values[$column] = $value;
                }
                if ($values) {
                    $rows[$line] = $values;
                    self::limite($rows);
                }
            }
            $base1904 = in_array((string) $book->workbookPr['date1904'], ['1', 'true'], true);
            return self::mapear($rows, true, $base1904);
        } finally {
            $zip->close();
        }
    }

    private static function xml(ZipArchive $zip, string $path): SimpleXMLElement
    {
        $info = $zip->statName($path);
        if (!$info || $info['size'] > self::XML_MAX) {
            throw new RuntimeException('Parte obrigatória do XLSX ausente ou acima do limite.');
        }
        $bytes = $zip->getFromName($path, self::XML_MAX + 1);
        if (!is_string($bytes) || str_contains($bytes, "\0") || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $bytes)) {
            throw new RuntimeException('Estrutura XML inválida no XLSX.');
        }
        $doc = @simplexml_load_string($bytes, SimpleXMLElement::class, LIBXML_NONET);
        if (!$doc) {
            throw new RuntimeException('Não foi possível ler a estrutura do XLSX.');
        }
        return $doc;
    }

    private static function stringXml(SimpleXMLElement $node): string
    {
        $value = (string) $node->t;
        foreach ($node->r as $run) {
            $value .= (string) $run->t;
        }
        return $value;
    }

    private static function coluna(string $ref): int
    {
        if (!preg_match('/^([A-Z]{1,3})[1-9][0-9]{0,6}$/D', $ref, $m)) {
            throw new RuntimeException('Referência de coluna inválida no XLSX.');
        }
        $number = 0;
        foreach (str_split($m[1]) as $letter) {
            $number = $number * 26 + ord($letter) - 64;
        }
        return $number - 1;
    }

    private static function limite(array $rows): void
    {
        if (count($rows) > self::MAX_LINHAS + 1) {
            throw new RuntimeException('O arquivo deve conter até ' . self::MAX_LINHAS . ' movimentos. Divida-o em partes.');
        }
    }

    private static function mapear(array $rows, bool $excel, bool $base1904 = false): array
    {
        $headerLine = array_key_first($rows);
        $head = $headerLine === null ? [] : $rows[$headerLine];
        unset($rows[$headerLine]);
        // Preserve a numeração original, inclusive quando há linhas vazias no arquivo.
        if (!$head || !$rows) {
            throw new RuntimeException('Inclua o cabeçalho do modelo e pelo menos um movimento.');
        }
        $fields = [];
        foreach ($head as $column => $value) {
            $field = strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $value)));
            if ($field === '') {
                continue;
            }
            if (!isset(Movimento::CAMPOS[$field]) || in_array($field, $fields, true)) {
                throw new RuntimeException('Cabeçalho desconhecido ou duplicado. Use as colunas da planilha modelo.');
            }
            $fields[$column] = $field;
        }
        $missing = array_diff(Movimento::OBRIGATORIOS, $fields);
        if ($missing) {
            throw new RuntimeException('Colunas obrigatórias ausentes: ' . implode(', ', $missing) . '.');
        }
        $result = [];
        foreach ($rows as $line => $cells) {
            $data = [];
            foreach ($cells as $column => $value) {
                if (trim($value) === '') {
                    continue;
                }
                if (!isset($fields[$column])) {
                    $result[$line] = new RuntimeException('Há dados em uma coluna sem cabeçalho.');
                    continue 2;
                }
                $name = $fields[$column];
                if ($excel && $name === 'competencia' && preg_match('/^\d{4,5}(?:\.0+)?$/D', $value)) {
                    $base = new DateTimeImmutable($base1904 ? '1904-01-01' : '1899-12-30');
                    $value = $base->modify('+' . (int) $value . ' days')->format('Y-m-d');
                }
                $data[$name] = $value;
            }
            $result[$line] = $data;
        }
        return $result;
    }
}
