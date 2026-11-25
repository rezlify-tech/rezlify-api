import type { SiteTemplate } from "@/lib/sites";

/**
 * Store templates, built from scratch (not the older store looks). Each one is a whole online
 * shop: home, all products, each product, and the bag. The owner's style choices (fonts,
 * corners, buttons) sit on top of the template's own.
 */

export type ShopTemplate = Extract<SiteTemplate, `shop-${string}`>;

export type ShopSpec = {
  /** Which set of parts draws it (header, home, product cards, footer). */
  kind: "atelier" | "market";
  title: string;
  text: string;
  bestFor: string;
  palette: { bg: string; soft: string; card: string; ink: string; muted: string; line: string; dark: string; darkInk: string; darkMuted: string };
  /** Heading and body fonts until the owner picks a pair, and the Google Fonts families for them. */
  fonts: { head: string; body: string; headWeight: number; google: string };
  /** Corners until the owner picks: px. */
  corners: { sm: string; md: string; lg: string; btn: string };
  /** Small uppercase labels with wide letter spacing (nav, buttons, kickers). */
  spaced: boolean;
};

export const SHOP_TEMPLATES: Record<ShopTemplate, ShopSpec> = {
  "shop-atelier": {
    kind: "atelier",
    title: "Atelier",
    text: "Calm and elegant: big photos, serif headings, lots of space.",
    bestFor: "Fashion, fabrics, bags, shoes, beauty, jewellery",
    palette: { bg: "#F7F3EE", soft: "#EFE8DF", card: "#FBF8F4", ink: "#1C1915", muted: "#6B5A45", line: "#E5DDD2", dark: "#1C1915", darkInk: "#F7F3EE", darkMuted: "#C8B29A" },
    fonts: { head: "Cormorant Garamond", body: "Inter", headWeight: 500, google: "family=Cormorant+Garamond:ital,wght@0,500;0,600;1,500&family=Inter:wght@400;500;600" },
    corners: { sm: "0px", md: "0px", lg: "0px", btn: "0px" },
    spaced: true,
  },
  "shop-market": {
    kind: "market",
    title: "Market",
    text: "Big and busy: many products, brands and deals on one page.",
    bestFor: "Phones, gadgets, sneakers, big stores, supermarkets, many brands",
    palette: { bg: "#FFFFFF", soft: "#F2F2F2", card: "#F7F7F7", ink: "#111111", muted: "#6B6B6B", line: "#E4E4E4", dark: "#111111", darkInk: "#FFFFFF", darkMuted: "#A3A3A3" },
    fonts: { head: "Archivo", body: "Inter", headWeight: 700, google: "family=Archivo:wght@500;600;700;800&family=Inter:wght@400;500;600" },
    corners: { sm: "0px", md: "0px", lg: "0px", btn: "0px" },
    spaced: true,
  },
};

export const isShopTemplate = (t: string | null | undefined): t is ShopTemplate => Boolean(t && t in SHOP_TEMPLATES);
