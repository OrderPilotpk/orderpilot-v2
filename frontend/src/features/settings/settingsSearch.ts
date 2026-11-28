/** What the settings search looks at: the section's name, its one-line hint and a few words people actually type. */
export interface SearchableSection {
  label: string;
  hint: string;
  /** Extra words that live inside the section but are not in its name, for example "password" for Account. */
  keywords?: string;
}

/**
 * Sections that match what was typed. Every word has to appear somewhere in the name, hint or keywords, in any order,
 * ignoring capitals. An empty or blank query keeps every section.
 */
export function filterSettingsSections<T extends SearchableSection>(sections: readonly T[], query: string): T[] {
  const words = query.toLowerCase().split(/\s+/).filter(Boolean);
  if (words.length === 0) return [...sections];

  return sections.filter((section) => {
    const haystack = `${section.label} ${section.hint} ${section.keywords ?? ''}`.toLowerCase();

    return words.every((word) => haystack.includes(word));
  });
}
