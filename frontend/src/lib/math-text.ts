/**
 * Gemini sometimes writes chemistry/maths as LaTeX (`$H_2O$`, `$CO_2 \to O_2$`). The
 * summary page has no TeX renderer, so the dollar signs showed up as raw text.
 * This converts the common inline cases to plain HTML (subscripts, superscripts,
 * arrows) without pulling in a math library. Anything it does not recognise is left
 * exactly as written, and plain prices like "$5 and $6" are never touched because a
 * match must contain `_`, `^` or a backslash command.
 */
const INLINE_MATH = /\$(?!\s)([^$<>\n]{1,120}?)(?<!\s)\$/g;

const COMMANDS: Record<string, string> = {
  to: "→",
  rightarrow: "→",
  leftarrow: "←",
  rightleftharpoons: "⇌",
  times: "×",
  cdot: "·",
  pm: "±",
  approx: "≈",
  neq: "≠",
  leq: "≤",
  geq: "≥",
  degree: "°",
  alpha: "α",
  beta: "β",
  gamma: "γ",
  delta: "δ",
  Delta: "Δ",
  mu: "μ",
  pi: "π",
  sigma: "σ",
  lambda: "λ",
};

function convert(inner: string): string | null {
  if (!/[_^\\]/.test(inner)) return null;

  let out = inner
    .replace(/\\(?:text|mathrm|mathbf|textbf|ce)\s*\{([^{}]*)\}/g, "$1")
    .replace(/\\([A-Za-z]+)/g, (whole, name: string) => COMMANDS[name] ?? whole)
    .replace(/_\{([^{}]*)\}/g, "<sub>$1</sub>")
    .replace(/_([A-Za-z0-9+-])/g, "<sub>$1</sub>")
    .replace(/\^\{([^{}]*)\}/g, "<sup>$1</sup>")
    .replace(/\^([A-Za-z0-9+-])/g, "<sup>$1</sup>");

  // A leftover backslash means a command we do not know; show the original instead.
  if (/\\[A-Za-z]/.test(out)) return null;
  out = out.replace(/\s+/g, " ").trim();

  return out;
}

export function simplifyInlineMath(html: string): string {
  if (!html || !html.includes("$")) return html;

  return html.replace(INLINE_MATH, (whole, inner: string) => convert(inner) ?? whole);
}
