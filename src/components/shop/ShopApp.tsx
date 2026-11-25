"use client";

import { createContext, useCallback, useContext, useEffect, useMemo, useState } from "react";
import { BrandLogo } from "@/components/sites/BrandLogo";
import { EditPhoto, EditText, SectionEdit } from "@/components/sites/SectionEdit";
import { Icon, Img } from "@/components/store/kit";
import { brandOf } from "@/lib/brand-mark";
import { accentVars, readable } from "@/lib/color";
import { useCart } from "@/lib/cart";
import { encodeCart, quoteCart, type CartQuote } from "@/lib/orders";
import type { ShopPage } from "@/lib/server/shops";
import { styleClass, styleOf, styleVars } from "@/lib/site-style";
import { POLICY_TITLES, type PolicyKey, type ProductQuery, type SiteContent, type SitePublic, type StoreFeed, type StoreProductPage, type StoreProducts } from "@/lib/sites";
import type { ListingSummary } from "@/lib/types";
import { cn } from "@/lib/utils";
import { MarketCard, MarketFooter, MarketHeader, MarketHome } from "./Market";
import { ShopHome } from "./ShopHome";
import { PolicyPage, ProductPage, ProductsPage, TrackPage } from "./ShopPages";
import { SHOP_TEMPLATES, type ShopSpec, type ShopTemplate } from "./templates";

/**
 * A store website from one of the shop templates (Atelier first). Built from scratch: its own
 * header, home, all-products page, product page and bag. The bag lives on the visitor's device;
 * checkout is on Rezlify for now, where the payment is held until the order arrives.
 *
 * Layout follows the page's own width (container queries), so the builder's preview matches a phone.
 */

export type ShopView =
  | { kind: "home" }
  | { kind: "products"; result: StoreProducts | null; query: ProductQuery }
  | { kind: "product"; product: StoreProductPage }
  | { kind: "policy"; policy: PolicyKey }
  | { kind: "track" };

type Links = {
  home: string;
  products: (q?: Record<string, string | null | undefined>) => string;
  product: (l: Pick<ListingSummary, "id" | "slug">) => string;
  page: (path: string) => string;
  /** Where an announcement or banner goes: products, buynow, deals, category:slug, product:id. */
  target: (link: string | null) => string | null;
};

type Shop = {
  c: SiteContent;
  spec: ShopSpec;
  template: ShopTemplate;
  site: Pick<SitePublic, "shop"> & { name?: string | null };
  page: ShopPage | null;
  store: StoreFeed | null;
  rezlify: string;
  links: Links;
  framed: boolean;
  view: ShopView;
  accent: string;
  shopName: string;
  /** The visitor's bag (none in the builder's preview). */
  cart: ReturnType<typeof useCart> | null;
  openBag: () => void;
  checkoutHref: (lines: { id: string; quantity: number }[]) => string;
};

const ShopCtx = createContext<Shop | null>(null);
export function useShop(): Shop {
  const s = useContext(ShopCtx);
  if (!s) throw new Error("useShop outside a shop website");
  return s;
}

export const WRAP = "mx-auto w-full max-w-[1280px] px-5 @3xl:px-8";

/** Adds query values to a link that may already have some (e.g. ?preview=). */
function withQuery(href: string, values: Record<string, string | null | undefined>): string {
  const [path, query = ""] = href.split("?");
  const params = new URLSearchParams(query);
  for (const [k, v] of Object.entries(values)) {
    if (v) params.set(k, v);
    else params.delete(k);
  }
  const q = params.toString();
  return q ? `${path}?${q}` : path;
}

/** ₦ from kobo. */
export const naira = (kobo: number) => `₦${Math.round(kobo / 100).toLocaleString("en-NG")}`;

type Props = {
  content: SiteContent;
  template: ShopTemplate;
  site: Pick<SitePublic, "shop"> & { name?: string | null };
  page: ShopPage | null;
  rezlify: string;
  store: StoreFeed | null;
  productsHref: string | null;
  productHref: string | null;
  pageHref: string | null;
  homeHref?: string;
  view: ShopView;
  framed?: boolean;
};

export function ShopApp({ content: c, template, site, page, rezlify, store, productsHref, productHref, pageHref, homeHref = "/", view, framed = false }: Props) {
  const spec = SHOP_TEMPLATES[template];
  const accent = c.theme.accent ?? "#0B6B45";
  const shopOn = !framed && Boolean(site.name);
  const cartState = useCart(shopOn ? (site.name ?? null) : null);
  const [bag, setBag] = useState(false);
  const openBag = useCallback(() => setBag(true), []);

  const links = useMemo<Links>(() => {
    const base = productsHref ?? `${rezlify}/shops/${site.shop.slug}`;
    return {
      home: homeHref,
      products: (q) => (q ? withQuery(base, q) : base),
      product: (l) => (productHref ? productHref.replace("{slug}", `${l.slug}-${l.id}`) : `${rezlify}/item/${l.slug}-${l.id}`),
      page: (path) => (pageHref ? pageHref.replace("{page}", path) : `${homeHref.replace(/\/$/, "")}/${path}`),
      target: (link) => {
        if (!link) return null;
        const all = (q?: Record<string, string>) => (q ? withQuery(base, q) : base);
        if (link === "products") return all();
        if (link === "buynow") return all({ buy_now: "1" });
        if (link === "deals") return all({ sort: "price_asc" });
        if (link.startsWith("category:")) return all({ category: link.slice(9) });
        if (link.startsWith("product:")) return productHref ? productHref.replace("{slug}", `item-${link.slice(8)}`) : `${rezlify}/item/item-${link.slice(8)}`;
        return null;
      },
    };
  }, [productsHref, productHref, pageHref, homeHref, rezlify, site.shop.slug]);

  const shop: Shop = {
    c,
    spec,
    template,
    site,
    page,
    store,
    rezlify,
    links,
    framed,
    view,
    accent,
    shopName: page?.shop.name ?? site.shop.name,
    cart: shopOn ? cartState : null,
    openBag,
    checkoutHref: (lines) => `${rezlify}/checkout/cart?items=${encodeURIComponent(encodeCart(lines))}&from=${encodeURIComponent(site.name ?? "")}`,
  };

  // The template's own look, with the owner's style choices (fonts, corners, buttons) on top.
  const style = styleOf(c.theme);
  const p = spec.palette;
  const vars = {
    ["--sh-bg" as string]: p.bg,
    ["--sh-soft" as string]: p.soft,
    ["--sh-card" as string]: p.card,
    ["--sh-ink" as string]: p.ink,
    ["--sh-muted" as string]: p.muted,
    ["--sh-line" as string]: p.line,
    ["--sh-dark" as string]: p.dark,
    ["--sh-dark-ink" as string]: p.darkInk,
    ["--sh-dark-muted" as string]: p.darkMuted,
    ["--sh-accent" as string]: accent,
    ["--sh-accent-ink" as string]: readable(accent).ink,
    ["--rz-font-head" as string]: `"${spec.fonts.head}", Georgia, serif`,
    ["--rz-font-body" as string]: `"${spec.fonts.body}", system-ui, sans-serif`,
    ["--rz-head-weight" as string]: String(spec.fonts.headWeight),
    ["--rz-r-sm" as string]: spec.corners.sm,
    ["--rz-r-md" as string]: spec.corners.md,
    ["--rz-r-lg" as string]: spec.corners.lg,
    ["--rz-r-btn" as string]: spec.corners.btn,
    ["--bz-ink" as string]: p.ink,
    ["--bz-accent" as string]: accent,
    ...accentVars(accent),
    ...styleVars({ ...style, texture: "none" }),
  } as React.CSSProperties;
  const ownFonts = style.font !== "auto";

  return (
    <ShopCtx.Provider value={shop}>
      <div
        style={vars}
        // In the builder's preview, links to the shop's own pages open in a new tab (not over the builder).
        onClickCapture={
          framed
            ? (e) => {
                const el = e.target as HTMLElement;
                if (el.closest("[data-edit-path]")) return;
                const href = el.closest("a")?.getAttribute("href");
                if (!href || href.startsWith("#")) return;
                e.preventDefault();
                window.open(href, "_blank", "noopener");
              }
            : undefined
        }
        className={cn("@container relative min-h-full overflow-x-clip bg-[var(--sh-bg)] text-[var(--sh-ink)] antialiased [font-family:var(--rz-font-body)]", styleClass({ ...style, texture: "none" }))}>
        {!ownFonts ? <link rel="stylesheet" href={`https://fonts.googleapis.com/css2?${spec.fonts.google}&display=swap`} precedence="default" /> : null}
        <style>{`@keyframes sh-in{from{opacity:0;transform:translateX(24px)}to{opacity:1;transform:none}}.sh-in{animation:sh-in .35s cubic-bezier(.2,.7,.2,1) both}@media (prefers-reduced-motion:reduce){.sh-in{animation:none!important}}`}</style>
        {spec.kind === "market" ? <MarketAnnouncement /> : <Announcement />}
        <Header />
        <main>
          {view.kind === "products" ? (
            <ProductsPage result={view.result} query={view.query} />
          ) : view.kind === "product" ? (
            <ProductPage product={view.product} />
          ) : view.kind === "policy" ? (
            <PolicyPage policy={view.policy} />
          ) : view.kind === "track" ? (
            <TrackPage />
          ) : (
            spec.kind === "market" ? <MarketHome /> : <ShopHome />
          )}
        </main>
        {spec.kind === "market" ? <MarketFooter /> : <Footer />}
        <Bag open={bag} onClose={() => setBag(false)} />
      </div>
    </ShopCtx.Provider>
  );
}

/* --------------------------------- helpers --------------------------------- */

/** Template words the owner can change by clicking them; null hides them (faint in the builder). */
export function T({ k, def, as = "span", className, max = 120, multiline }: { k: string; def: string | null | undefined; as?: "span" | "p" | "h1" | "h2" | "h3"; className?: string; max?: number; multiline?: boolean }) {
  const { c } = useShop();
  const editing = Boolean(useContext(SectionEdit)?.setText);
  const texts = c.texts ?? {};
  const own = Object.prototype.hasOwnProperty.call(texts, k);
  const value = own ? texts[k] : def;
  if (!value && !editing) return null;
  return <EditText path={`texts:${k}`} value={value ?? ""} as={as as "span"} className={className} max={max} multiline={multiline} placeholder={def ?? "Add a short line (optional)"} />;
}

/** Headings in the template's display font. */
export const head = "[font-family:var(--rz-font-head)] [font-weight:var(--rz-head-weight)]";

/** Small, wide-spaced uppercase labels. */
export function useLabel(): string {
  const { spec } = useShop();
  return spec.spaced ? "text-[12px] uppercase tracking-[0.22em]" : "text-[13px] font-semibold";
}

export function btn(kind: "solid" | "outline" | "light" = "solid", size: "md" | "lg" = "lg") {
  return cn(
    "inline-flex shrink-0 items-center justify-center gap-2 whitespace-nowrap rounded-[var(--rz-r-btn)] text-[12px] font-semibold uppercase tracking-[0.2em] transition disabled:opacity-50",
    size === "lg" ? "h-[54px] px-8" : "h-11 px-5",
    kind === "solid" && "bz-solid bg-[var(--sh-ink)] text-[var(--sh-bg)] hover:opacity-90",
    kind === "outline" && "border border-[var(--sh-ink)] text-[var(--sh-ink)] hover:bg-[var(--sh-ink)] hover:text-[var(--sh-bg)]",
    kind === "light" && "bg-[var(--sh-bg)] text-[var(--sh-ink)] hover:opacity-90",
  );
}

/** A photo, or a calm tinted block until there is one. */
export function Photo({ src, className, alt = "", x = 50, y = 50 }: { src: string | null | undefined; className?: string; alt?: string; x?: number; y?: number }) {
  if (src) return <Img src={src} alt={alt} className={cn("object-cover [object-position:var(--fx)_var(--fy)]", className)} style={{ ["--fx" as string]: `${x}%`, ["--fy" as string]: `${y}%` }} />;
  return <span aria-hidden className={cn("block bg-[linear-gradient(160deg,#D8CBB9,#B9A48D)]", className)} />;
}

/** Photos to dress the page: the ones the owner placed, their own, then their products'. */
export function usePool(): (i: number) => string | null {
  const { c, page, store } = useShop();
  const products = Object.values(store?.shelves ?? {})
    .flat()
    .map((l) => l?.photo?.url);
  const pool = [c.heroPhotoUrl, ...(c.galleryPhotos ?? []).map((g) => g.url), ...(page?.shop.photos ?? []).map((ph) => ph.url), ...products].filter(
    (u, i, all): u is string => Boolean(u) && all.indexOf(u) === i,
  );
  return (i) => (pool.length ? pool[i % pool.length] : null);
}

/** A placed photo (with its focus point), else one from the pool, with "Change photo" in the builder. */
export function SlotPhoto({ slot, fallback, className, frame }: { slot: string; fallback: number; className?: string; frame?: string }) {
  const { c } = useShop();
  const pool = usePool();
  const placed = c.images?.[slot];
  return (
    <span className={cn("relative block", frame)}>
      <Photo src={placed?.url ?? pool(fallback)} x={placed?.x} y={placed?.y} className={className} />
      <EditPhoto slot={slot} />
    </span>
  );
}

/** One product in a grid: photo, name, price, and a quick "Add" when it can be bought now. */
export function ProductCard({ item, number }: { item: ListingSummary; number?: number }) {
  const { links, cart, openBag, spec } = useShop();
  const label = useLabel();
  if (spec.kind === "market") return <MarketCard item={item} />;
  const soldOut = item.inStock === false;
  return (
    <article className="group relative">
      {number !== undefined ? <span className={cn(head, "block text-[15px] text-[var(--sh-muted)]")}>{String(number).padStart(2, "0")}</span> : null}
      <a href={links.product(item)} className={cn("relative block overflow-hidden rounded-[var(--rz-r-md)] bg-[var(--sh-soft)]", number !== undefined && "mt-2")}>
        <Photo src={item.photo?.url} alt={item.title} className="aspect-[4/5] w-full transition duration-700 group-hover:scale-[1.04]" />
        {soldOut ? <span className={cn(label, "absolute left-3 top-3 bg-[var(--sh-bg)] px-2.5 py-1 text-[10px]")}>Sold out</span> : null}
      </a>
      {cart && item.canBuyNow && !soldOut ? (
        <button
          type="button"
          onClick={() => {
            cart.add(item.id);
            openBag();
          }}
          aria-label={`Add ${item.title} to bag`}
          className="absolute right-3 top-[calc(var(--card-top,0px)+12px)] flex h-10 w-10 items-center justify-center rounded-full bg-[var(--sh-bg)] text-[var(--sh-ink)] opacity-0 shadow-sm transition group-hover:opacity-100 focus:opacity-100 [@media(hover:none)]:opacity-100"
          style={number !== undefined ? { ["--card-top" as string]: "30px" } : undefined}
        >
          <Icon name="plus" className="h-4 w-4" />
        </button>
      ) : null}
      <a href={links.product(item)} className="block">
        <h3 className={cn(head, "mt-4 line-clamp-2 text-[22px] leading-[1.15] @3xl:text-[24px]")}>{item.title}</h3>
        <p className="mt-1.5 text-[15px] font-semibold tracking-[0.02em]">{naira(item.price)}</p>
      </a>
    </article>
  );
}

/* ------------------------------- announcement ------------------------------ */

function Announcement() {
  const { c, links } = useShop();
  const label = useLabel();
  const own = c.store?.announcement;
  const editing = Boolean(useContext(SectionEdit)?.setText);
  if (!own?.text && !editing && !c.texts?.["shop/announce"]) return null;
  const inner = <T k="shop/announce" def={own?.text ?? null} max={90} />;
  return (
    <div className={cn(label, "border-b border-[var(--sh-line)] px-5 py-3 text-center text-[11px] @3xl:text-[12px]")}>
      {own?.link && links.target(own.link) ? <a href={links.target(own.link)!}>{inner}</a> : inner}
    </div>
  );
}

/** Market's strip on top: small, centred, bold uppercase (The Mix). */
function MarketAnnouncement() {
  const { c, links } = useShop();
  const editing = Boolean(useContext(SectionEdit)?.setText);
  const own = c.store?.announcement;
  if (!own?.text && !editing && !c.texts?.["shop/announce"]) return null;
  const inner = <T k="shop/announce" def={own?.text ?? null} max={90} />;
  return (
    <div className="border-b border-[var(--sh-line)] px-5 py-2.5 text-center text-[11px] font-bold uppercase tracking-[0.16em]">
      {own?.link && links.target(own.link) ? <a href={links.target(own.link)!}>{inner}</a> : inner}
    </div>
  );
}

/* --------------------------------- header --------------------------------- */

function useMenu() {
  const { store, links } = useShop();
  return (store?.menu ?? store?.categories ?? []).slice(0, 8).map((cat) => ({ key: cat.slug, label: cat.name, href: links.products({ category: cat.slug }) }));
}

function Header() {
  const { c, site, page, accent, links, cart, openBag, shopName, framed } = useShop();
  const label = useLabel();
  const menu = useMenu();
  const [open, setOpen] = useState(false);
  const [search, setSearch] = useState(false);
  const { spec } = useShop();
  if (spec.kind === "market") {
    return (
      <>
        <MarketHeader onMenu={() => setOpen(true)} onSearch={() => setSearch(true)} />
        {open ? <Menu menu={menu} onClose={() => setOpen(false)} /> : null}
        {search ? <Search onClose={() => setSearch(false)} /> : null}
      </>
    );
  }

  const logo = (
    <a href={links.home} className="flex min-w-0 justify-center">
      <BrandLogo
        brand={brandOf(c.brand, shopName)}
        shopName={shopName}
        shopPhoto={site.shop.logoUrl ?? page?.shop.profilePhotoUrl ?? null}
        accent={accent}
        size={40}
        nameClass={cn(head, "truncate text-[28px] leading-none tracking-[0.01em] @3xl:text-[38px]")}
      />
    </a>
  );

  return (
    <>
      <header className={cn("z-30 border-b border-[var(--sh-line)] bg-[var(--sh-bg)]/95 backdrop-blur", framed ? "relative" : "sticky top-0")}>
        <div className={cn(WRAP, "grid h-[72px] grid-cols-[1fr_auto_1fr] items-center gap-4 @3xl:h-[96px]")}>
          <nav className="flex items-center gap-7">
            <button type="button" onClick={() => setOpen(true)} aria-label="Menu" className="-ml-2 flex h-11 w-11 items-center justify-center @5xl:hidden">
              <Icon name="menu" className="h-6 w-6" />
            </button>
            <a href={links.products()} className={cn(label, "hidden hover:opacity-70 @5xl:inline")}>
              <T k="nav/all" def="Shop all" max={20} />
            </a>
            {menu.slice(0, 3).map((m) => (
              <a key={m.key} href={m.href} className={cn(label, "hidden hover:opacity-70 @5xl:inline")}>
                {m.label}
              </a>
            ))}
          </nav>
          {logo}
          <div className="flex items-center justify-end gap-1 @3xl:gap-5">
            <button type="button" onClick={() => setSearch(true)} className={cn(label, "flex h-11 items-center gap-2 px-2 hover:opacity-70")} aria-label="Search">
              <Icon name="search" className="h-5 w-5 @3xl:hidden" />
              <span className="hidden @3xl:inline">Search</span>
            </button>
            <button type="button" onClick={openBag} className={cn(label, "flex h-11 items-center gap-2 px-2 hover:opacity-70")} aria-label={`Bag, ${cart?.count ?? 0} items`}>
              <Icon name="bag" className="h-5 w-5 @3xl:hidden" />
              <span className="hidden @3xl:inline">Bag</span>
              <span className="tabular-nums">({cart?.count ?? 0})</span>
            </button>
          </div>
        </div>
      </header>
      {open ? <Menu menu={menu} onClose={() => setOpen(false)} /> : null}
      {search ? <Search onClose={() => setSearch(false)} /> : null}
    </>
  );
}

function Menu({ menu, onClose }: { menu: { key: string; label: string; href: string }[]; onClose: () => void }) {
  const { framed, links, c } = useShop();
  const label = useLabel();
  const policies = (Object.keys(POLICY_TITLES) as PolicyKey[]).filter((k) => c.store?.policies?.[k]);
  return (
    <div className={cn(framed ? "absolute" : "fixed", "inset-0 z-50")} role="dialog" aria-modal aria-label="Menu">
      <button type="button" aria-label="Close" onClick={onClose} className="absolute inset-0 bg-black/40" />
      <div className="sh-in absolute inset-y-0 left-0 flex w-[86%] max-w-sm flex-col overflow-y-auto bg-[var(--sh-bg)] p-6">
        <button type="button" onClick={onClose} aria-label="Close menu" className="-ml-2 flex h-11 w-11 items-center justify-center">
          <Icon name="close" className="h-6 w-6" />
        </button>
        <nav className="mt-6 flex flex-col">
          <a href={links.products()} onClick={onClose} className={cn(head, "border-b border-[var(--sh-line)] py-4 text-[28px]")}>
            Shop all
          </a>
          {menu.map((m) => (
            <a key={m.key} href={m.href} onClick={onClose} className={cn(head, "border-b border-[var(--sh-line)] py-4 text-[28px]")}>
              {m.label}
            </a>
          ))}
        </nav>
        <div className={cn(label, "mt-auto flex flex-col gap-4 pt-10 text-[11px] text-[var(--sh-muted)]")}>
          {policies.map((k) => (
            <a key={k} href={links.page(`policies/${k}`)}>
              {POLICY_TITLES[k]}
            </a>
          ))}
        </div>
      </div>
    </div>
  );
}

function Search({ onClose }: { onClose: () => void }) {
  const { framed, links } = useShop();
  const [q, setQ] = useState("");
  return (
    <div className={cn(framed ? "absolute" : "fixed", "inset-0 z-50")} role="dialog" aria-modal aria-label="Search">
      <button type="button" aria-label="Close" onClick={onClose} className="absolute inset-0 bg-black/40" />
      <form
        onSubmit={(e) => {
          e.preventDefault();
          if (q.trim()) window.location.href = links.products({ q: q.trim() });
        }}
        className="sh-in absolute inset-x-0 top-0 bg-[var(--sh-bg)] py-8"
      >
        <div className={cn(WRAP, "flex items-center gap-4")}>
          <Icon name="search" className="h-6 w-6 shrink-0 text-[var(--sh-muted)]" />
          <input autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="What are you looking for?" aria-label="Search the shop" className={cn(head, "min-w-0 flex-1 bg-transparent text-[28px] outline-none placeholder:text-[var(--sh-muted)]/60 @3xl:text-[40px]")} />
          <button type="button" onClick={onClose} aria-label="Close search" className="flex h-11 w-11 items-center justify-center">
            <Icon name="close" className="h-6 w-6" />
          </button>
        </div>
      </form>
    </div>
  );
}

/* --------------------------------- footer --------------------------------- */

function Footer() {
  const { c, links, shopName, site, page } = useShop();
  const label = useLabel();
  const menu = useMenu();
  const policies = (Object.keys(POLICY_TITLES) as PolicyKey[]).filter((k) => c.store?.policies?.[k]);
  const socials = Object.entries(c.socials ?? {}).filter(([, v]) => v) as [string, string][];
  const wa = c.contact.whatsapp;
  const intl = (n: string) => {
    const d = n.replace(/\D/g, "");
    return d.startsWith("0") ? `234${d.slice(1)}` : d;
  };
  return (
    <footer className="mt-24 border-t border-[var(--sh-line)] @3xl:mt-32">
      <div className={cn(WRAP, "grid gap-10 py-16 @3xl:grid-cols-[1.4fr_1fr_1fr_1fr] @3xl:py-20")}>
        <div>
          <p className={cn(head, "text-[34px] leading-none")}>{shopName}</p>
          <T k="footer/text" def={[page?.shop.city ?? site.shop.place, "Pay safely through Rezlify"].filter(Boolean).join(" · ")} as="p" max={140} className="mt-4 block max-w-xs text-[15px] leading-relaxed text-[var(--sh-muted)]" />
        </div>
        <div className={cn(label, "flex flex-col gap-3 text-[11px]")}>
          <b className="font-semibold">Shop</b>
          <a href={links.products()} className="text-[var(--sh-muted)] hover:text-[var(--sh-ink)]">
            Shop all
          </a>
          {menu.slice(0, 5).map((m) => (
            <a key={m.key} href={m.href} className="text-[var(--sh-muted)] hover:text-[var(--sh-ink)]">
              {m.label}
            </a>
          ))}
        </div>
        <div className={cn(label, "flex flex-col gap-3 text-[11px]")}>
          <b className="font-semibold">Help</b>
          {wa ? (
            <a href={`https://wa.me/${intl(wa)}`} target="_blank" rel="noopener noreferrer" className="text-[var(--sh-muted)] hover:text-[var(--sh-ink)]">
              Chat on WhatsApp
            </a>
          ) : null}
          {c.contact.phone ? (
            <a href={`tel:${c.contact.phone}`} className="text-[var(--sh-muted)] hover:text-[var(--sh-ink)]">
              Call {c.contact.phone}
            </a>
          ) : null}
          {policies.map((k) => (
            <a key={k} href={links.page(`policies/${k}`)} className="text-[var(--sh-muted)] hover:text-[var(--sh-ink)]">
              {POLICY_TITLES[k]}
            </a>
          ))}
        </div>
        {socials.length ? (
          <div className={cn(label, "flex flex-col gap-3 text-[11px]")}>
            <b className="font-semibold">Follow</b>
            {socials.map(([k, v]) => (
              <a key={k} href={v} target="_blank" rel="noopener noreferrer" className="capitalize text-[var(--sh-muted)] hover:text-[var(--sh-ink)]">
                {k === "x" ? "X" : k}
              </a>
            ))}
          </div>
        ) : null}
      </div>
      {/* Their name, big and faint, as the last thing on the page. */}
      <div aria-hidden className={cn(WRAP, "overflow-hidden")}>
        <p className={cn(head, "select-none whitespace-nowrap text-center text-[clamp(64px,17cqw,240px)] leading-[0.8] text-[var(--sh-ink)] opacity-[0.07]")}>{shopName}</p>
      </div>
      <div className="border-t border-[var(--sh-line)]">
        <div className={cn(WRAP, label, "flex flex-col gap-2 py-6 text-[10px] text-[var(--sh-muted)] @2xl:flex-row @2xl:justify-between")}>
          <span>
            © {new Date().getFullYear()} {shopName}
          </span>
          <span className="flex items-center gap-1.5">
            <Icon name="shield" className="h-3.5 w-3.5" /> Payments protected by Rezlify
          </span>
        </div>
      </div>
    </footer>
  );
}

/* ----------------------------------- bag ----------------------------------- */

function Bag({ open, onClose }: { open: boolean; onClose: () => void }) {
  const { cart, framed, checkoutHref } = useShop();
  const label = useLabel();
  const [quote, setQuote] = useState<CartQuote | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const lines = useMemo(() => cart?.lines ?? [], [cart?.lines]);
  const key = encodeCart(lines);

  useEffect(() => {
    if (!open || !cart) return;
    if (!lines.length) {
      setQuote(null);
      return;
    }
    let live = true;
    setLoading(true);
    setError("");
    const t = window.setTimeout(() => {
      quoteCart(lines)
        .then((q) => live && setQuote(q))
        .catch((e) => live && setError(e instanceof Error ? e.message : "We couldn't check your bag."))
        .finally(() => live && setLoading(false));
    }, 200);
    return () => {
      live = false;
      window.clearTimeout(t);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- the bag's content (key) is what matters
  }, [open, key]);

  if (!open) return null;
  const change = (id: string, quantity: number) => cart?.set(quantity <= 0 ? lines.filter((l) => l.id !== id) : lines.map((l) => (l.id === id ? { ...l, quantity } : l)));
  const ok = (quote?.items ?? []).filter((i) => i.available);
  const href = checkoutHref(lines.filter((l) => ok.some((i) => i.listingId === l.id)));

  return (
    <div className={cn(framed ? "absolute" : "fixed", "inset-0 z-50")} role="dialog" aria-modal aria-label="Your bag">
      <button type="button" aria-label="Close" onClick={onClose} className="absolute inset-0 bg-black/40" />
      <div className="sh-in absolute inset-y-0 right-0 flex w-full max-w-md flex-col bg-[var(--sh-bg)]">
        <div className="flex items-center justify-between border-b border-[var(--sh-line)] px-6 py-5">
          <p className={cn(head, "text-[30px] leading-none")}>Your bag{cart?.count ? ` (${cart.count})` : ""}</p>
          <button type="button" onClick={onClose} aria-label="Close bag" className="-mr-2 flex h-11 w-11 items-center justify-center">
            <Icon name="close" className="h-6 w-6" />
          </button>
        </div>
        <div className="flex-1 overflow-y-auto px-6 py-6">
          {!cart ? (
            <p className="py-20 text-center text-[var(--sh-muted)]">Your customers&apos; bags open here on your live website.</p>
          ) : !lines.length ? (
            <div className="py-20 text-center">
              <p className={cn(head, "text-[28px]")}>Your bag is empty</p>
              <p className="mt-2 text-[var(--sh-muted)]">Add something you love.</p>
            </div>
          ) : (
            <ul className="space-y-6">
              {lines.map((l) => {
                const item = quote?.items.find((i) => i.listingId === l.id);
                return (
                  <li key={l.id} className="flex gap-4">
                    <Photo src={item?.photoUrl} className="h-28 w-[88px] shrink-0 rounded-[var(--rz-r-sm)]" />
                    <div className="min-w-0 flex-1">
                      <p className={cn(head, "line-clamp-2 text-[20px] leading-tight")}>{item?.title ?? (loading ? "Checking…" : "Product")}</p>
                      {item?.available ? <p className="mt-1 text-[14px] font-semibold">{naira((item.unitPrice ?? 0) * l.quantity)}</p> : item ? <p className="mt-1 text-[13px] font-semibold text-[#A8361C]">{item.problem}</p> : null}
                      {item?.trimmed ? <p className="text-[12px] text-[var(--sh-muted)]">Only {item.maxQuantity} left</p> : null}
                      <div className="mt-3 flex items-center gap-4">
                        {item?.available ? <Stepper value={l.quantity} max={item.maxQuantity} onChange={(q) => change(l.id, q)} /> : null}
                        <button type="button" onClick={() => change(l.id, 0)} className={cn(label, "text-[10px] text-[var(--sh-muted)] underline underline-offset-4 hover:text-[var(--sh-ink)]")}>
                          Remove
                        </button>
                      </div>
                    </div>
                  </li>
                );
              })}
            </ul>
          )}
          {quote?.problems.length ? (
            <div className="mt-6 space-y-1 bg-[var(--sh-soft)] px-4 py-3 text-[14px]">
              {quote.problems.map((p) => (
                <p key={p}>{p}</p>
              ))}
            </div>
          ) : null}
          {error ? <p className="mt-4 text-[14px] text-[#A8361C]">{error}</p> : null}
        </div>
        {cart && lines.length ? (
          <div className="border-t border-[var(--sh-line)] px-6 pb-[max(env(safe-area-inset-bottom),1.5rem)] pt-5">
            <div className="flex items-baseline justify-between">
              <span className={cn(label, "text-[11px] text-[var(--sh-muted)]")}>Subtotal</span>
              <span className="text-[22px] font-semibold tabular-nums">{quote ? naira(quote.total) : "…"}</span>
            </div>
            <a href={quote?.canCheckout ? href : undefined} aria-disabled={!quote?.canCheckout} className={cn(btn("solid"), "mt-5 w-full", !quote?.canCheckout && "pointer-events-none opacity-50")}>
              {loading && !quote ? "Checking prices…" : "Check out"}
            </a>
            <p className="mt-3 flex items-center justify-center gap-1.5 text-center text-[12px] text-[var(--sh-muted)]">
              <Icon name="shield" className="h-3.5 w-3.5" />
              One payment, held safely by Rezlify until your order arrives
            </p>
          </div>
        ) : null}
      </div>
    </div>
  );
}

export function Stepper({ value, max, onChange, big }: { value: number; max: number; onChange: (n: number) => void; big?: boolean }) {
  return (
    <span className={cn("inline-flex items-center border border-[var(--sh-line)]", big ? "h-[54px]" : "h-10")}>
      <button type="button" aria-label="One less" disabled={value <= 1 && big} onClick={() => onChange(value - 1)} className={cn("flex h-full items-center justify-center disabled:opacity-30", big ? "w-12" : "w-10")}>
        <Icon name="minus" className="h-3.5 w-3.5" />
      </button>
      <span className="w-8 text-center text-[15px] tabular-nums">{value}</span>
      <button type="button" aria-label="One more" disabled={value >= max} onClick={() => onChange(value + 1)} className={cn("flex h-full items-center justify-center disabled:opacity-30", big ? "w-12" : "w-10")}>
        <Icon name="plus" className="h-3.5 w-3.5" />
      </button>
    </span>
  );
}
