import { Fragment, type ReactNode } from "react";

/**
 * Minimal Markdown renderer for AI answers (STUDENT-AI-2).
 *
 * It builds React elements only: no HTML string is ever parsed or injected, so
 * raw HTML in an answer stays inert text. Links are limited to http(s)/mailto.
 * Supports headings, bold, italics, inline code, fenced code, ordered and
 * unordered lists, tables, blockquotes and horizontal rules. Each block uses
 * dir="auto" so Hebrew/Arabic answers align correctly.
 */

function safeHref(url: string): string | null {
  return /^(https?:\/\/|mailto:)/i.test(url.trim()) ? url.trim() : null;
}

function inline(text: string, keyPrefix: string): ReactNode[] {
  const out: ReactNode[] = [];
  const re =
    /(\*\*([^*]+)\*\*|__([^_]+)__|\*([^*\s][^*]*)\*|`([^`]+)`|\[([^\]]+)\]\(([^)\s]+)\))/g;
  let last = 0;
  let m: RegExpExecArray | null;
  let i = 0;
  while ((m = re.exec(text)) !== null) {
    if (m.index > last) out.push(text.slice(last, m.index));
    const key = `${keyPrefix}-${i++}`;
    if (m[2] ?? m[3]) out.push(<strong key={key}>{m[2] ?? m[3]}</strong>);
    else if (m[4]) out.push(<em key={key}>{m[4]}</em>);
    else if (m[5])
      out.push(
        <code key={key} dir="ltr" className="rounded bg-muted px-1 py-0.5 font-mono text-[0.85em]">
          {m[5]}
        </code>,
      );
    else if (m[6]) {
      const href = safeHref(m[7]);
      out.push(
        href ? (
          <a
            key={key}
            href={href}
            target="_blank"
            rel="noopener noreferrer nofollow"
            className="text-primary underline"
          >
            {m[6]}
          </a>
        ) : (
          m[6]
        ),
      );
    }
    last = m.index + m[0].length;
  }
  if (last < text.length) out.push(text.slice(last));
  return out;
}

const isTableSep = (l: string) => /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test(l);
const splitRow = (l: string) =>
  l
    .trim()
    .replace(/^\||\|$/g, "")
    .split("|")
    .map((c) => c.trim());

export function SafeMarkdown({ text, className }: { text: string; className?: string }) {
  const lines = (text ?? "").replace(/\r\n?/g, "\n").split("\n");
  const blocks: ReactNode[] = [];
  let i = 0;
  let k = 0;
  while (i < lines.length) {
    const line = lines[i];
    if (!line.trim()) {
      i++;
      continue;
    }
    if (/^```/.test(line)) {
      const buf: string[] = [];
      i++;
      while (i < lines.length && !/^```/.test(lines[i])) buf.push(lines[i++]);
      i++;
      blocks.push(
        <pre
          key={k++}
          dir="ltr"
          className="overflow-x-auto rounded-lg bg-muted p-3 font-mono text-xs"
        >
          <code>{buf.join("\n")}</code>
        </pre>,
      );
      continue;
    }
    const h = /^(#{1,4})\s+(.*)$/.exec(line);
    if (h) {
      blocks.push(
        <p key={k++} dir="auto" className="mt-2 font-bold">
          {inline(h[2], `h${k}`)}
        </p>,
      );
      i++;
      continue;
    }
    if (/^\s*([-*_])\1{2,}\s*$/.test(line)) {
      blocks.push(<hr key={k++} className="my-2 border-border" />);
      i++;
      continue;
    }
    if (line.includes("|") && i + 1 < lines.length && isTableSep(lines[i + 1])) {
      const head = splitRow(line);
      i += 2;
      const rows: string[][] = [];
      while (i < lines.length && lines[i].includes("|") && lines[i].trim()) {
        rows.push(splitRow(lines[i++]));
      }
      blocks.push(
        <div key={k++} className="overflow-x-auto">
          <table dir="auto" className="my-2 w-full border-collapse text-sm">
            <thead>
              <tr>
                {head.map((c, ci) => (
                  <th key={ci} className="border border-border bg-muted px-2 py-1 text-start">
                    {inline(c, `th${k}-${ci}`)}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {rows.map((r, ri) => (
                <tr key={ri}>
                  {r.map((c, ci) => (
                    <td key={ci} className="border border-border px-2 py-1 text-start">
                      {inline(c, `td${k}-${ri}-${ci}`)}
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>,
      );
      continue;
    }
    if (/^\s*>\s?/.test(line)) {
      const buf: string[] = [];
      while (i < lines.length && /^\s*>\s?/.test(lines[i])) buf.push(lines[i++].replace(/^\s*>\s?/, ""));
      blocks.push(
        <blockquote key={k++} dir="auto" className="border-s-2 border-primary/40 ps-3 italic">
          {inline(buf.join(" "), `q${k}`)}
        </blockquote>,
      );
      continue;
    }
    const ul = /^\s*[-*•]\s+/;
    const ol = /^\s*\d+[.)]\s+/;
    if (ul.test(line) || ol.test(line)) {
      const ordered = ol.test(line);
      const re = ordered ? ol : ul;
      const items: string[] = [];
      while (i < lines.length && re.test(lines[i])) items.push(lines[i++].replace(re, ""));
      const Tag = ordered ? "ol" : "ul";
      blocks.push(
        <Tag
          key={k++}
          dir="auto"
          className={`${ordered ? "list-decimal" : "list-disc"} ms-5 space-y-1`}
        >
          {items.map((it, ii) => (
            <li key={ii}>{inline(it, `li${k}-${ii}`)}</li>
          ))}
        </Tag>,
      );
      continue;
    }
    const buf: string[] = [];
    while (
      i < lines.length &&
      lines[i].trim() &&
      !/^(```|#{1,4}\s|\s*[-*•]\s+|\s*\d+[.)]\s+|\s*>)/.test(lines[i])
    ) {
      buf.push(lines[i++]);
    }
    blocks.push(
      <p key={k++} dir="auto" className="leading-relaxed">
        {buf.map((b, bi) => (
          <Fragment key={bi}>
            {bi > 0 && <br />}
            {inline(b, `p${k}-${bi}`)}
          </Fragment>
        ))}
      </p>,
    );
  }
  return <div className={`space-y-2 ${className ?? ""}`}>{blocks}</div>;
}
