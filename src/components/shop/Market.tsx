"use client";

import { useContext } from "react";
import { BrandLogo } from "@/components/sites/BrandLogo";
import { Editable, EditPhoto, EditText, SectionEdit } from "@/components/sites/SectionEdit";
import { Icon } from "@/components/store/kit";
import { brandOf } from "@/lib/brand-mark";
import { POLICY_TITLES, type PolicyKey, type SiteSection, type StoreShelf } from "@/lib/sites";
import type { ListingSummary } from "@/lib/types";
import { cn } from "@/lib/utils";
import { btn, head, naira, Photo, T, usePool, useShop, WRAP } from "./ShopApp";

/**
 * Market: the big-catalogue store template (from The Mix and E-Business). A white page with
 * bold uppercase headings, black category tiles, rows of products on grey with a quick "+",
 * a moving strip of news, brands taken from their products, and four promises at the bottom.
 * It shares the bag, search, product page and all-products page with the other shop templates.
 */

const label = "text-[11px] font-semibold uppercase tracking-[0.18em]";
// Written out here (not built from ShopApp's): this file and ShopApp import each other.
const title = "[font-family:var(--rz-font-head)] [font-weight:var(--rz-head-weight)] text-[22px] uppercase tracking-[0.14em] @3xl:text-[28px]";

/* ---------------------------------- header --------------------------------- */

export function MarketHeader({ onMenu, onSearch }: { onMenu: () => void; onSearch: () => void }) {
  const { c, site, page, accent, links, cart, openBag, shopName, framed, store } = useShop();
  const menu = (store?.menu ?? store?.categories ?? []).slice(0, 6);
  const [first, ...rest] = menu;
  return (
    <header className={cn("z-30 border-b border-[var(--sh-line)] bg-[var(--sh-bg)]", framed ? "relative" : "sticky top-0")}>
      <div className={cn(WRAP, "flex h-[68px] items-center gap-6 @3xl:h-[84px]")}>
        <button type="button" onClick={onMenu} aria-label="Menu" className="-ml-2 flex h-11 w-11 items-center justify-center @5xl:hidden">
          <Icon name="menu" className="h-6 w-6" />
        </button>
        <a href={links.home} className="min-w-0">
          <BrandLogo
            brand={brandOf(c.brand, shopName)}
            shopName={shopName}
            shopPhoto={site.shop.logoUrl ?? page?.shop.profilePhotoUrl ?? null}
            accent={accent}
            size={36}
            letterFallback
            nameClass={cn(head, "truncate text-[20px] uppercase tracking-[0.04em]")}
          />
        </a>
        <nav className={cn(label, "mx-auto hidden items-center gap-7 @5xl:flex")}>
          {first ? (
            <a href={links.products({ category: first.slug })} className="text-[var(--sh-accent)] hover:opacity-70">
              {first.name}
            </a>
          ) : null}
          <a href={links.products()} className="hover:opacity-70">
            <T k="nav/new" def="New in" max={20} />
          </a>
          {rest.map((m) => (
            <a key={m.slug} href={links.products({ category: m.slug })} className="hover:opacity-70">
              {m.name}
            </a>
          ))}
        </nav>
        <div className="ml-auto flex items-center gap-1 @5xl:ml-0">
          <button type="button" onClick={onSearch} aria-label="Search" className="flex h-11 w-11 items-center justify-center hover:opacity-70">
            <Icon name="search" className="h-[22px] w-[22px]" />
          </button>
          <button type="button" onClick={openBag} aria-label={`Bag, ${cart?.count ?? 0} items`} className="relative flex h-11 w-11 items-center justify-center hover:opacity-70">
            <Icon name="bag" className="h-[22px] w-[22px]" />
            {cart?.count ? <span className="absolute right-1 top-1 flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-[var(--sh-accent)] px-1 text-[10px] font-bold text-[var(--sh-accent-ink)]">{cart.count}</span> : null}
          </button>
        </div>
      </div>
    </header>
  );
}

/* ------------------------------- product card ------------------------------- */

export function MarketCard({ item }: { item: ListingSummary }) {
  const { links, cart, openBag } = useShop();
  const soldOut = item.inStock === false;
  return (
    <article className="group">
      <div className="relative">
        <a href={links.product(item)} className="relative block overflow-hidden bg-[var(--sh-card)]">
          <Photo src={item.photo?.url} alt={item.title} className="aspect-square w-full mix-blend-multiply transition duration-500 group-hover:scale-[1.04]" />
          {soldOut ? <span className="absolute left-2 top-2 bg-[var(--sh-ink)] px-2 py-1 text-[10px] font-bold uppercase tracking-[0.1em] text-white">Sold out</span> : null}
        </a>
        {cart && item.canBuyNow && !soldOut ? (
          <button
            type="button"
            onClick={() => {
              cart.add(item.id);
              openBag();
            }}
            aria-label={`Add ${item.title} to bag`}
            className="absolute bottom-2 right-2 flex h-9 w-9 items-center justify-center bg-[var(--sh-bg)] text-[var(--sh-ink)] shadow-sm transition hover:bg-[var(--sh-ink)] hover:text-[var(--sh-bg)]"
          >
            <Icon name="plus" className="h-4 w-4" />
          </button>
        ) : null}
      </div>
      <a href={links.product(item)} className="mt-3 block text-center">
        {item.brand ? <span className="block text-[10px] font-semibold uppercase tracking-[0.16em] text-[var(--sh-muted)]">{item.brand}</span> : null}
        <span className="mt-1 line-clamp-2 block text-[14px] leading-snug">{item.title}</span>
        <span className="mt-1.5 block text-[14px] font-bold tabular-nums">{naira(item.price)}</span>
      </a>
    </article>
  );
}

/* ----------------------------------- home ----------------------------------- */

const SHELF_WORDS: Record<StoreShelf, string> = {
  new: "New arrivals",
  featured: "Our picks",
  hot: "Trending now",
  popular: "Best sellers",
  deals: "Deals under {price}",
  buynow: "Ready to buy now",
};
const SHELVES: StoreShelf[] = ["new", "featured", "hot", "popular", "deals", "buynow"];

export function MarketHome() {
  const { c, store } = useShop();
  const on = c.sections.filter((s) => s.on).map((s) => s.key);
  let soft = false;
  return (
    <>
      <Editable k="top" fixed>
        <Hero />
      </Editable>
      <Ticker />
      <Promos />
      {!store?.total ? <Empty /> : null}
      {on.map((k) => {
        const shelf = (SHELVES as string[]).includes(k) || k.startsWith("col:");
        const grey = shelf ? (soft = !soft) : false;
        return (
          <Editable key={k} k={k}>
            <Section k={k} grey={grey} />
          </Editable>
        );
      })}
      <Brands />
      <Updates />
      <Promise />
    </>
  );
}

function Section({ k, grey }: { k: SiteSection; grey: boolean }) {
  const { store, c, links } = useShop();
  if ((SHELVES as string[]).includes(k)) {
    const items = store?.shelves?.[k as StoreShelf] ?? [];
    if (!items.length) return null;
    const name = SHELF_WORDS[k as StoreShelf].replace("{price}", store?.dealsUnder ? naira(store.dealsUnder * 100) : "a little");
    const more = k === "deals" ? links.products({ sort: "price_asc" }) : k === "buynow" ? links.products({ buy_now: "1" }) : k === "hot" ? links.products({ sort: "hot" }) : k === "popular" ? links.products({ sort: "popular" }) : links.products();
    return <Row id={k} kicker={null} name={name} items={items} more={more} grey={grey} />;
  }
  if (k.startsWith("col:")) {
    const id = k.slice(4);
    const col = c.collections?.find((x) => x.id === id);
    const items = store?.collections?.[id] ?? [];
    return col && items.length ? <Row id={`col-${id}`} kicker={col.text} name={col.title} items={items} more={links.products()} grey={grey} own /> : null;
  }
  switch (k) {
    case "categories":
      return (store?.categories?.length ?? 0) > 0 ? <Tiles /> : null;
    case "about":
      return c.about?.trim() ? <About /> : null;
    case "gallery":
      return (c.galleryPhotos ?? []).some((g) => g.url) ? <Strip /> : null;
    case "testimonials":
      return c.testimonials.length ? <Voices /> : null;
    case "faq":
      return c.faq.length ? <Faq /> : null;
    case "cta":
      return c.cta?.title ? <Closing /> : null;
    default:
      return null;
  }
}

/** A wide photo with big bold words on the left. */
function Hero() {
  const { c, links, shopName } = useShop();
  const pool = usePool();
  const placed = c.images?.hero;
  return (
    <section className="relative isolate overflow-hidden bg-[var(--sh-dark)] text-white">
      <Photo src={placed?.url ?? pool(0)} x={placed?.x} y={placed?.y} className="absolute inset-0 -z-10 h-full w-full opacity-80" />
      <EditPhoto slot="hero" className="right-4 top-4 z-10" />
      <span aria-hidden className="absolute inset-0 -z-10 bg-gradient-to-r from-black/60 via-black/20 to-transparent" />
      <div className={cn(WRAP, "flex min-h-[420px] flex-col justify-center py-16 @3xl:min-h-[560px]")}>
        <T k="hero/kicker" def="Official store" className={cn(label, "block text-white/80")} max={40} />
        <h1 className={cn(head, "mt-4 max-w-3xl break-words text-[clamp(40px,9cqw,88px)] uppercase leading-[0.95] tracking-[-0.01em]")}>
          <EditText path="headline" value={c.headline?.trim() || shopName} max={80} />
        </h1>
        <T k="hero/intro" def="Genuine products, fair prices and delivery across Nigeria. Pay safely through Rezlify." as="p" max={200} className="mt-5 block max-w-lg text-[16px] leading-relaxed text-white/85" />
        <div className="mt-8 flex flex-wrap gap-3">
          <a href={links.products()} className={btn("light", "md")}>
            <T k="hero/button" def="Shop now" max={24} />
          </a>
        </div>
      </div>
    </section>
  );
}

/** A black strip of short lines that moves (still for people who prefer less motion). */
function Ticker() {
  const { c } = useShop();
  const editing = Boolean(useContext(SectionEdit)?.setText);
  const own = c.texts?.["market/ticker"];
  const text = own === undefined ? [c.store?.announcement?.text, "Delivery across Nigeria", "Pay safely through Rezlify", c.contact.whatsapp ? "Questions? Chat on WhatsApp" : null].filter(Boolean).join("  •  ") : own;
  if (!text && !editing) return null;
  if (editing) {
    return (
      <div className={cn(label, "bg-[var(--sh-dark)] px-5 py-3 text-center text-[10px] text-white")}>
        <T k="market/ticker" def={text || null} max={200} />
      </div>
    );
  }
  return (
    <div className={cn(label, "overflow-hidden bg-[var(--sh-dark)] py-3 text-[10px] text-white")} aria-label={text ?? undefined}>
      <div aria-hidden className="flex w-max animate-[mk-scroll_40s_linear_infinite] gap-12 whitespace-nowrap motion-reduce:animate-none">
        {Array.from({ length: 6 }).map((_, i) => (
          <span key={i}>{text}</span>
        ))}
      </div>
      <style>{`@keyframes mk-scroll{from{transform:translateX(0)}to{transform:translateX(-50%)}}`}</style>
    </div>
  );
}

/** Their banners as wide split bands: photo on one side, words and a button on the other. */
function Promos() {
  const { c, links } = useShop();
  const banners = (c.store?.banners ?? []).filter((b) => b.photoUrl).slice(0, 2);
  if (!banners.length) return null;
  return (
    <div className="space-y-0">
      {banners.map((b, i) => (
        <section key={i} className="grid @3xl:grid-cols-2">
          <Photo src={b.photoUrl} alt="" className={cn("aspect-[16/10] w-full @3xl:aspect-auto @3xl:h-full @3xl:min-h-[380px]", i % 2 === 1 && "@3xl:order-2")} />
          <div className="flex flex-col items-center justify-center bg-[var(--sh-soft)] px-6 py-14 text-center">
            {b.title ? <p className={cn(head, "text-[32px] uppercase leading-none @3xl:text-[48px]")}>{b.title}</p> : null}
            {b.text ? <p className="mt-4 max-w-sm text-[15px] text-[var(--sh-muted)]">{b.text}</p> : null}
            <a href={links.target(b.link) ?? links.products()} className={cn(btn("solid", "md"), "mt-7")}>
              {b.button || "Shop now"}
            </a>
          </div>
        </section>
      ))}
    </div>
  );
}

function Row({ id, kicker, name, items, more, grey, own }: { id: string; kicker: string | null; name: string; items: ListingSummary[]; more: string; grey: boolean; own?: boolean }) {
  return (
    <section className={cn("py-16 @3xl:py-20", grey && "bg-[var(--sh-soft)]")}>
      <div className={WRAP}>
        <div className="mb-10 text-center">
          {own ? kicker ? <p className={cn(label, "text-[var(--sh-muted)]")}>{kicker}</p> : null : <T k={`${id}/kicker`} def={null} className={cn(label, "block text-[var(--sh-muted)]")} max={40} />}
          {own ? <h2 className={cn(title, "mt-2")}>{name}</h2> : <T k={`${id}/title`} def={name} as="h2" max={60} className={cn(title, "mt-2 block")} />}
        </div>
        <div className="grid grid-cols-2 gap-x-3 gap-y-8 @3xl:grid-cols-4 @3xl:gap-x-5 @6xl:grid-cols-5">
          {items.slice(0, 10).map((l) => (
            <MarketCard key={l.id} item={l} />
          ))}
        </div>
        <div className="mt-10 text-center">
          <a href={more} className={btn("solid", "md")}>
            {own ? `Shop ${name}` : <T k={`${id}/button`} def={`Shop ${name.toLowerCase()}`} max={30} />}
          </a>
        </div>
      </div>
    </section>
  );
}

/** Black tiles, one per category (The Mix's discount tiles, with their categories). */
function Tiles() {
  const { store, links } = useShop();
  const cats = (store?.categories ?? []).slice(0, 8);
  return (
    <section className={cn(WRAP, "py-16 @3xl:py-20")}>
      <T k="categories/title" def="Shop by category" as="h2" max={50} className={cn(title, "mb-10 block text-center")} />
      <div className="grid grid-cols-2 gap-3 @3xl:grid-cols-4 @3xl:gap-4">
        {cats.map((cat) => (
          <a key={cat.slug} href={links.products({ category: cat.slug })} className="group relative flex aspect-[4/3] flex-col items-center justify-center overflow-hidden bg-[var(--sh-dark)] p-4 text-center text-white">
            {cat.photoUrl ? <Photo src={cat.photoUrl} alt="" className="absolute inset-0 h-full w-full opacity-25 transition duration-500 group-hover:scale-105 group-hover:opacity-35" /> : null}
            <span className="relative">
              <span className={cn(head, "block text-[22px] uppercase leading-tight @3xl:text-[30px]")}>{cat.name}</span>
              <span className={cn(label, "mt-3 inline-block border-b border-white/70 pb-0.5 text-[10px] text-white/85")}>Shop now · {cat.count}</span>
            </span>
          </a>
        ))}
      </div>
    </section>
  );
}

function About() {
  const { c } = useShop();
  return (
    <section className={cn(WRAP, "max-w-[860px] py-16 text-center @3xl:py-20")}>
      <T k="about/title" def="About us" as="h2" max={40} className={cn(title, "block")} />
      <EditText path="about" value={c.about} as="p" multiline max={1500} className="mt-6 block whitespace-pre-line text-[16px] leading-relaxed text-[var(--sh-muted)]" placeholder="Tell customers about your store" />
    </section>
  );
}

function Strip() {
  const { c } = useShop();
  const photos = (c.galleryPhotos ?? []).filter((g) => g.url).slice(0, 4);
  const ig = c.socials?.instagram;
  return (
    <section className={cn(WRAP, "py-16 @3xl:py-20")}>
      <T k="gallery/title" def="In the shop" as="h2" max={40} className={cn(title, "mb-10 block text-center")} />
      <div className="grid grid-cols-2 gap-3 @3xl:grid-cols-4 @3xl:gap-4">
        {photos.map((p) => (
          <Photo key={p.id} src={p.url} className="aspect-square w-full" />
        ))}
      </div>
      {ig ? (
        <p className="mt-8 text-center">
          <a href={ig} target="_blank" rel="noopener noreferrer" className={cn(label, "inline-flex items-center gap-2 hover:opacity-70")}>
            <Icon name="instagram" className="h-4 w-4" /> Follow us
          </a>
        </p>
      ) : null}
    </section>
  );
}

function Voices() {
  const { c } = useShop();
  return (
    <section className="bg-[var(--sh-soft)] py-16 @3xl:py-20">
      <div className={WRAP}>
        <T k="testimonials/title" def="What customers say" as="h2" max={50} className={cn(title, "mb-10 block text-center")} />
        <div className="grid gap-4 @3xl:grid-cols-3">
          {c.testimonials.slice(0, 3).map((t, i) => (
            <figure key={i} className="bg-[var(--sh-bg)] p-7">
              <p className="tracking-[0.2em] text-[var(--sh-accent)]">★★★★★</p>
              <EditText path={`testimonials.${i}.quote`} value={t.quote} as="blockquote" multiline max={400} className="mt-4 block text-[15px] leading-relaxed" />
              <figcaption className={cn(label, "mt-5 text-[10px] text-[var(--sh-muted)]")}>{t.name}</figcaption>
            </figure>
          ))}
        </div>
      </div>
    </section>
  );
}

function Faq() {
  const { c } = useShop();
  return (
    <section className={cn(WRAP, "max-w-[860px] py-16 @3xl:py-20")}>
      <T k="faq/title" def="Questions" as="h2" max={40} className={cn(title, "mb-8 block text-center")} />
      <div className="divide-y divide-[var(--sh-line)] border-y border-[var(--sh-line)]">
        {c.faq.map((f, i) => (
          <details key={i} className="group py-5">
            <summary className="flex cursor-pointer list-none items-center justify-between gap-6 text-[16px] font-semibold">
              <EditText path={`faq.${i}.q`} value={f.q} max={120} />
              <Icon name="plus" className="h-4 w-4 shrink-0 transition group-open:rotate-45" />
            </summary>
            <EditText path={`faq.${i}.a`} value={f.a} as="p" multiline max={600} className="mt-3 block whitespace-pre-line text-[15px] leading-relaxed text-[var(--sh-muted)]" />
          </details>
        ))}
      </div>
    </section>
  );
}

function Closing() {
  const { c, links } = useShop();
  const cta = c.cta!;
  return (
    <section className="bg-[var(--sh-dark)] py-16 text-center text-white @3xl:py-24">
      <div className={WRAP}>
        <EditText path="cta.title" value={cta.title} as="h2" max={80} className={cn(head, "mx-auto block max-w-3xl text-[34px] uppercase leading-none @3xl:text-[56px]")} />
        <EditText path="cta.text" value={cta.text} as="p" max={160} className="mx-auto mt-5 block max-w-lg text-white/75" placeholder="Add a short line" />
        <a href={links.products()} className={cn(btn("light", "md"), "mt-8")}>
          <T k="cta/button" def="Shop now" max={24} />
        </a>
      </div>
    </section>
  );
}

/** The brands they sell, from their own products (shown when there are a few). */
function Brands() {
  const { store, links } = useShop();
  const counts = new Map<string, number>();
  Object.values(store?.shelves ?? {})
    .flat()
    .forEach((l) => l?.brand && counts.set(l.brand, (counts.get(l.brand) ?? 0) + 1));
  const brands = [...counts.entries()].sort((a, b) => b[1] - a[1]).slice(0, 8).map(([b]) => b);
  if (brands.length < 3) return null;
  return (
    <section className={cn(WRAP, "py-16 @3xl:py-20")}>
      <T k="brands/title" def="Our brands" as="h2" max={40} className={cn(title, "mb-10 block text-center")} />
      <div className="grid grid-cols-2 gap-px bg-[var(--sh-line)] @3xl:grid-cols-4">
        {brands.map((b) => (
          <a key={b} href={links.products({ q: b })} className={cn(head, "flex h-24 items-center justify-center bg-[var(--sh-bg)] px-4 text-center text-[20px] uppercase tracking-[0.06em] hover:bg-[var(--sh-soft)] @3xl:h-32 @3xl:text-[26px]")}>
            {b}
          </a>
        ))}
      </div>
    </section>
  );
}

/** "Stay in the loop": new arrivals and offers on WhatsApp (a real list, kept on their phone). */
function Updates() {
  const { c, shopName } = useShop();
  const wa = c.contact.whatsapp;
  if (!wa || c.texts?.["updates/title"] === null) return null;
  const intl = (n: string) => {
    const d = n.replace(/\D/g, "");
    return d.startsWith("0") ? `234${d.slice(1)}` : d;
  };
  return (
    <section className="border-t border-[var(--sh-line)] py-16 text-center @3xl:py-20">
      <div className={WRAP}>
        <T k="updates/kicker" def="Keep me updated" className={cn(label, "block text-[var(--sh-muted)]")} max={40} />
        <T k="updates/title" def={`Stay in the loop with ${shopName}`} as="h2" max={60} className={cn(title, "mt-3 block")} />
        <T k="updates/text" def="Be the first to know about new arrivals, restocks and offers." as="p" max={160} className="mx-auto mt-4 block max-w-md text-[15px] text-[var(--sh-muted)]" />
        <a href={`https://wa.me/${intl(wa)}?text=${encodeURIComponent(`Hello ${shopName}, please add me to your updates for new arrivals and offers.`)}`} target="_blank" rel="noopener noreferrer" className={cn(btn("solid", "md"), "mt-8")}>
          <Icon name="whatsapp" className="h-4 w-4" />
          <T k="updates/button" def="Get updates on WhatsApp" max={30} />
        </a>
      </div>
    </section>
  );
}

function Promise() {
  const { c } = useShop();
  const items = [
    { k: "delivery", icon: "truck" as const, def: "Delivery nationwide", sub: "Sent to your door across Nigeria" },
    { k: "returns", icon: "check" as const, def: c.store?.policies?.returns ? "Satisfied or refunded" : null, sub: "See our returns policy" },
    { k: "support", icon: "chat" as const, def: c.contact.whatsapp || c.contact.phone ? "Top support" : null, sub: "Questions? We reply quickly" },
    { k: "secure", icon: "shield" as const, def: "Secure payments", sub: "Held by Rezlify until it arrives" },
  ].filter((it) => it.def || c.texts?.[`promise/${it.k}`]);
  return (
    <section className="border-t border-[var(--sh-line)] py-14">
      <ul className={cn(WRAP, "grid grid-cols-2 gap-8 @5xl:grid-cols-4")}>
        {items.map((it) => (
          <li key={it.k} className="flex flex-col items-center text-center">
            <Icon name={it.icon} className="h-7 w-7" />
            <T k={`promise/${it.k}`} def={it.def} max={40} className={cn(label, "mt-4 block text-[10px]")} />
            <T k={`promise/${it.k}-text`} def={it.sub} as="p" max={80} className="mt-1.5 block max-w-[200px] text-[13px] text-[var(--sh-muted)]" />
          </li>
        ))}
      </ul>
    </section>
  );
}

function Empty() {
  return (
    <section className={cn(WRAP, "py-20 text-center")}>
      <p className={cn(title)}>New products are on the way</p>
      <p className="mx-auto mt-3 max-w-md text-[var(--sh-muted)]">Add products on Rezlify and they appear here by themselves.</p>
    </section>
  );
}

/* ---------------------------------- footer --------------------------------- */

export function MarketFooter() {
  const { c, links, shopName, store } = useShop();
  const menu = (store?.menu ?? store?.categories ?? []).slice(0, 6);
  const policies = (Object.keys(POLICY_TITLES) as PolicyKey[]).filter((k) => c.store?.policies?.[k]);
  const socials = Object.entries(c.socials ?? {}).filter(([, v]) => v) as [string, string][];
  return (
    <footer className="bg-[var(--sh-dark)] text-white">
      <div className={cn(WRAP, "grid gap-10 py-14 @3xl:grid-cols-[1.4fr_1fr_1fr_1fr]")}>
        <div>
          <p className={cn(head, "text-[22px] uppercase tracking-[0.04em]")}>{shopName}</p>
          <T k="footer/text" def={c.about?.trim().split("\n")[0]?.slice(0, 160) ?? null} as="p" max={160} className="mt-4 block max-w-xs text-[14px] leading-relaxed text-white/65" />
          {socials.length ? (
            <div className="mt-6 flex flex-wrap gap-4 text-[13px] capitalize text-white/80">
              {socials.map(([k, v]) => (
                <a key={k} href={v} target="_blank" rel="noopener noreferrer" className="hover:text-white">
                  {k === "x" ? "X" : k}
                </a>
              ))}
            </div>
          ) : null}
        </div>
        <FootCol name="Shop" items={[{ label: "All products", href: links.products() }, ...menu.map((m) => ({ label: m.name, href: links.products({ category: m.slug }) }))]} />
        <FootCol name="Help" items={[...policies.map((k) => ({ label: POLICY_TITLES[k], href: links.page(`policies/${k}`) })), { label: "Track an order", href: links.page("track") }]} />
        <FootCol
          name="Contact"
          items={[
            ...(c.contact.phone ? [{ label: c.contact.phone, href: `tel:${c.contact.phone}` }] : []),
            ...(c.contact.email ? [{ label: c.contact.email, href: `mailto:${c.contact.email}` }] : []),
          ]}
        />
      </div>
      <div className="border-t border-white/10">
        <div className={cn(WRAP, "flex flex-col gap-2 py-5 text-[12px] text-white/55 @2xl:flex-row @2xl:justify-between")}>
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

function FootCol({ name, items }: { name: string; items: { label: string; href: string }[] }) {
  if (!items.length) return null;
  return (
    <div>
      <p className={cn(label, "text-[10px] text-white/55")}>{name}</p>
      <ul className="mt-4 space-y-2.5 text-[14px] text-white/80">
        {items.map((it) => (
          <li key={it.label}>
            <a href={it.href} className="hover:text-white">
              {it.label}
            </a>
          </li>
        ))}
      </ul>
    </div>
  );
}
