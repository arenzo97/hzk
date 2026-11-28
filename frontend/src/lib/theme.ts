// Turns the accent colours from Site settings into CSS custom properties.

const HEX = /^#[0-9a-f]{6}$/i;

/** The value if it is a six-digit hex colour, otherwise null (never trust it into CSS unchecked). */
export function hexColor(value: string | null | undefined): string | null {
  return value && HEX.test(value) ? value.toLowerCase() : null;
}

/** WCAG relative luminance of a #rrggbb colour. */
function luminance(hex: string): number {
  const [r, g, b] = [1, 3, 5].map((i) => {
    const c = Number.parseInt(hex.slice(i, i + 2), 16) / 255;
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

const LIGHT_TEXT = '#ffffff';
const DARK_TEXT = '#16201f';

/** White or near-black, whichever reads better on the given background. */
export function readableTextOn(hex: string): string {
  const l = luminance(hex);
  const onWhite = 1.05 / (l + 0.05);
  const onDark = (l + 0.05) / (luminance(DARK_TEXT) + 0.05);
  return onWhite >= onDark ? LIGHT_TEXT : DARK_TEXT;
}

const declarations = (hex: string) =>
  `--color-accent:${hex};--color-on-accent:${readableTextOn(hex)};`;

/**
 * CSS overriding the stylesheet's default accent for light and dark mode.
 * Unlayered, so it wins over the Tailwind theme layer. Empty string if nothing is set.
 */
export function accentCss(light: string | null | undefined, dark: string | null | undefined): string {
  const lightHex = hexColor(light);
  const darkHex = hexColor(dark);
  let css = '';
  // Scoped to "not dark" so a light-only setting doesn't replace the default dark-mode accent.
  if (lightHex) css += `@media not all and (prefers-color-scheme: dark){:root{${declarations(lightHex)}}}`;
  if (darkHex) css += `@media (prefers-color-scheme: dark){:root{${declarations(darkHex)}}}`;
  return css;
}
