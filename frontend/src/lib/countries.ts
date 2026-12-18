/** ISO 3166-1 alpha-2 codes offered in the country pickers. */
const CODES =
  "AF AL DZ AD AO AR AM AU AT AZ BH BD BY BE BJ BO BA BW BR BN BG BF KH CM CA TD CL CN CO CD CG CR HR CU CY CZ DK DJ DO EC EG SV EE ET FI FR GA GE DE GH GR GT GN HT HN HU IS IN ID IR IQ IE IL IT CI JM JP JO KZ KE KW KG LA LV LB LY LT LU MG MW MY ML MT MR MU MX MD MC MN ME MA MZ MM NA NP NL NZ NI NE NG MK NO OM PK PS PA PY PE PH PL PT QA RO RU RW SA SN RS SG SK SI SO ZA KR SS ES LK SD SE CH SY TW TJ TZ TH TG TN TR TM UG UA AE GB US UY UZ VE VN YE ZM ZW".split(
    " ",
  );

export interface CountryOption {
  value: string; // English name, what colleges store
  label: string; // localized name
}

/** Countries sorted by their localized name; `extra` keeps any country already used by a college. */
export function countryList(locale: string, extra: string[] = []): CountryOption[] {
  let en: Intl.DisplayNames | null = null;
  let local: Intl.DisplayNames | null = null;
  try {
    en = new Intl.DisplayNames(["en"], { type: "region" });
    local = new Intl.DisplayNames([locale], { type: "region" });
  } catch {
    /* very old runtimes: fall back to codes */
  }
  const seen = new Set<string>();
  const rows: CountryOption[] = [];
  for (const code of CODES) {
    const value = en?.of(code) ?? code;
    if (seen.has(value)) continue;
    seen.add(value);
    rows.push({ value, label: local?.of(code) ?? value });
  }
  for (const name of extra) {
    if (!seen.has(name)) {
      seen.add(name);
      rows.push({ value: name, label: name });
    }
  }
  return rows.sort((a, b) => a.label.localeCompare(b.label, locale));
}
