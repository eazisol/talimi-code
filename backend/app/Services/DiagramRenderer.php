<?php

namespace App\Services;

/**
 * Turns a ```diagram block (JSON: {"type":"flow","nodes":[{id,label}],"edges":[{from,to,label}]}) into plain,
 * purifier-safe HTML: a table with one row per connection ([from] -label-> [to]) plus one row per unconnected node.
 * Only table/div/span with width, background and direction survive the summary purifier, so this works in the
 * editor (contenteditable), after saving and reloading, and in the mPDF export, and never needs SVG or script.
 *
 * Arrow direction follows the reading direction (right-to-left languages point left). Invalid or unsafe
 * specifications return null so the caller shows a neutral note, never the raw JSON.
 */
class DiagramRenderer
{
    private const MAX_NODES = 14;

    private const MAX_EDGES = 30;

    private const MAX_LABEL = 120;

    /** @return array{nodes: list<array{id: string, label: string}>, edges: list<array{from: string, to: string, label: string}>}|null */
    public static function parse(string $json): ?array
    {
        $d = json_decode(trim($json), true);
        if (! is_array($d) || ($d['type'] ?? 'flow') !== 'flow' || ! is_array($d['nodes'] ?? null)) {
            return null;
        }
        $nodes = [];
        foreach ($d['nodes'] as $n) {
            if (! is_array($n) || ! is_scalar($n['id'] ?? null) || ! is_scalar($n['label'] ?? null)) {
                return null;
            }
            $id = (string) $n['id'];
            $label = trim(strip_tags((string) $n['label']));
            if ($id === '' || isset($nodes[$id]) || $label === '') {
                return null;
            }
            $nodes[$id] = ['id' => $id, 'label' => mb_substr($label, 0, self::MAX_LABEL)];
        }
        if (count($nodes) < 2 || count($nodes) > self::MAX_NODES) {
            return null;
        }
        $edges = [];
        foreach ((array) ($d['edges'] ?? []) as $e) {
            if (! is_array($e) || ! isset($nodes[(string) ($e['from'] ?? '')], $nodes[(string) ($e['to'] ?? '')])) {
                return null; // a dangling edge means the model invented a node: reject the whole diagram
            }
            $edges[] = [
                'from' => (string) $e['from'],
                'to' => (string) $e['to'],
                'label' => is_scalar($e['label'] ?? null) ? mb_substr(trim(strip_tags((string) $e['label'])), 0, self::MAX_LABEL) : '',
            ];
        }
        if (count($edges) > self::MAX_EDGES) {
            return null;
        }

        return ['nodes' => array_values($nodes), 'edges' => $edges];
    }

    public static function render(string $json, bool $rtl = false): ?string
    {
        $spec = self::parse($json);
        if ($spec === null) {
            return null;
        }
        $label = fn (string $id) => htmlspecialchars(array_column($spec['nodes'], 'label', 'id')[$id], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $box = fn (string $text) => '<td style="background-color:#e8f0fe;text-align:center;width:36%">'.$text.'</td>';
        $arrow = $rtl ? '&larr;' : '&rarr;';

        $rows = [];
        $used = [];
        foreach ($spec['edges'] as $e) {
            $used[$e['from']] = $used[$e['to']] = true;
            $mid = '<td style="text-align:center;width:28%">'.($e['label'] !== '' ? htmlspecialchars($e['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'<br />' : '').$arrow.'</td>';
            $rows[] = '<tr>'.$box($label($e['from'])).$mid.$box($label($e['to'])).'</tr>';
        }
        foreach ($spec['nodes'] as $n) {
            if (! isset($used[$n['id']])) {
                $rows[] = '<tr>'.$box($label($n['id'])).'<td></td><td></td></tr>';
            }
        }

        return '<div dir="'.($rtl ? 'rtl' : 'ltr').'"><table style="width:100%"><tbody>'.implode('', $rows).'</tbody></table></div>';
    }
}
