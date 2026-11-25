"use client";

import { useState } from "react";
import { Icon } from "@/components/store/kit";
import { POLICY_TITLES, PRODUCT_SORTS, type PolicyKey, type ProductQuery, type StoreProductPage, type StoreProducts } from "@/lib/sites";
import { cn } from "@/lib/utils";
import { btn, head, naira, Photo, ProductCard, Stepper, useLabel, useShop, WRAP } from "./ShopApp";

/**
 * A shop template's own pages: every product (search, categories, sorting, pages), one product
 * (photos, price, bag, buy now, ask on WhatsApp, details, more like it) and the policies.
 */

function Crumbs({ items }: { items: { label: string; href?: string }[] }) {
  const { links } = useShop();
  const label = useLabel();
  const all = [{ label: "Home", href: links.home }, ...items];
  return (
    <nav aria-label="Breadcrumb" className={cn(label, "flex flex-wrap items-center gap-2 text-[10px] text-[var(--sh-muted)]")}>
      {all.map((c, i) => (
        <span key={i} className="flex items-center gap-2">
          {i > 0 ? <span aria-hidden>/</span> : null}
          {c.href && i < all.length - 1 ? (
            <a href={c.href} className="hover:text-[var(--sh-ink)]">
              {c.label}
            </a>
          ) : (
            <span aria-current={i === all.length - 1 ? "page" : undefined} className="text-[var(--sh-ink)]">
              {c.label}
            </span>
          )}
        </span>
      ))}
    </nav>
  );
}

/* ------------------------------- all products ------------------------------ */

export function ProductsPage({ result, query }: { result: StoreProducts | null; query: ProductQuery }) {
  const { links } = useShop();
  const label = useLabel();
  const [q, setQ] = useState(query.q ?? "");
  const cats = result?.categories ?? [];
  const current = cats.find((c) => c.slug === query.category) ?? null;
  const page = result?.meta.current_page ?? 1;
  const last = result?.meta.last_page ?? 1;
  const go = (values: Record<string, string | null | undefined>) => links.products({ q: query.q, category: query.category, sort: query.sort, buy_now: query.buy_now, ...values, page: values.page ?? null });
  const title = query.q ? `“${query.q}”` : current ? current.name : query.buy_now ? "Buy it now" : "Shop all";

  return (
    <div className={cn(WRAP, "pt-10 @3xl:pt-14")}>
      <Crumbs items={[{ label: "Shop", href: links.products() }, ...(current || query.q ? [{ label: title }] : [])]} />
      <div className="mt-8 flex flex-wrap items-end justify-between gap-6">
        <div>
          <h1 className={cn(head, "text-[52px] leading-none @3xl:text-[80px]")}>{title}</h1>
          {result ? <p className={cn(label, "mt-4 text-[11px] text-[var(--sh-muted)]")}>{result.meta.total} pieces</p> : null}
        </div>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            window.location.href = go({ q: q.trim() || null });
          }}
          className="flex w-full items-center gap-3 border-b border-[var(--sh-ink)] pb-2 @3xl:w-80"
        >
          <Icon name="search" className="h-5 w-5 shrink-0 text-[var(--sh-muted)]" />
          <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search" aria-label="Search the shop" className="min-w-0 flex-1 bg-transparent text-[16px] outline-none placeholder:text-[var(--sh-muted)]" />
        </form>
      </div>

      <div className="mt-10 flex flex-wrap items-center justify-between gap-4 border-y border-[var(--sh-line)] py-4">
        <div className="-mx-1 flex gap-1.5 overflow-x-auto px-1 [scrollbar-width:none]">
          <a href={go({ category: null })} className={cn(label, "shrink-0 rounded-[var(--rz-r-btn)] px-3.5 py-2 text-[10px]", !query.category ? "bg-[var(--sh-ink)] text-[var(--sh-bg)]" : "hover:bg-[var(--sh-soft)]")}>
            All
          </a>
          {cats.map((c) => (
            <a key={c.slug} href={go({ category: c.slug })} className={cn(label, "shrink-0 rounded-[var(--rz-r-btn)] px-3.5 py-2 text-[10px]", query.category === c.slug ? "bg-[var(--sh-ink)] text-[var(--sh-bg)]" : "hover:bg-[var(--sh-soft)]")}>
              {c.name}
            </a>
          ))}
        </div>
        <label className={cn(label, "flex items-center gap-2 text-[10px]")}>
          Sort
          <select value={query.sort ?? "newest"} onChange={(e) => (window.location.href = go({ sort: e.target.value === "newest" ? null : e.target.value }))} className="bg-transparent text-[13px] normal-case tracking-normal outline-none">
            {PRODUCT_SORTS.map(([v, t]) => (
              <option key={v} value={v}>
                {t}
              </option>
            ))}
          </select>
        </label>
      </div>

      {!result ? (
        <p className="py-24 text-center text-[var(--sh-muted)]">We couldn&apos;t load the products. Please try again in a minute.</p>
      ) : !result.data.length ? (
        <div className="py-24 text-center">
          <p className={cn(head, "text-[34px]")}>Nothing here yet</p>
          <a href={links.products()} className={cn(btn("outline", "md"), "mt-6")}>
            See everything
          </a>
        </div>
      ) : (
        <div className="mt-10 grid grid-cols-2 gap-x-4 gap-y-12 @3xl:gap-x-8 @5xl:grid-cols-4">
          {result.data.map((l) => (
            <ProductCard key={l.id} item={l} />
          ))}
        </div>
      )}

      {last > 1 ? (
        <nav aria-label="Pages" className={cn(label, "mt-16 flex items-center justify-center gap-6 text-[11px]")}>
          {page > 1 ? <a href={go({ page: String(page - 1) })}>← Previous</a> : <span className="opacity-30">← Previous</span>}
          <span className="tabular-nums text-[var(--sh-muted)]">
            {page} / {last}
          </span>
          {page < last ? <a href={go({ page: String(page + 1) })}>Next →</a> : <span className="opacity-30">Next →</span>}
        </nav>
      ) : null}
    </div>
  );
}

/* ------------------------------- one product ------------------------------- */

export function ProductPage({ product }: { product: StoreProductPage }) {
  const { links, cart, openBag, checkoutHref, c, framed } = useShop();
  const label = useLabel();
  const l = product.data;
  const photos = l.photos.length ? l.photos : l.photo ? [l.photo] : [];
  const [shown, setShown] = useState(0);
  const [qty, setQty] = useState(1);
  const canBuy = l.canBuyNow && !product.soldOut;
  const max = Math.max(1, Math.min(20, product.stock || 1));
  const wa = c.contact.whatsapp;
  const intl = (n: string) => {
    const d = n.replace(/\D/g, "");
    return d.startsWith("0") ? `234${d.slice(1)}` : d;
  };
  const pageUrl = typeof window !== "undefined" ? window.location.href.split("?")[0] : "";
  const ask = wa ? `https://wa.me/${intl(wa)}?text=${encodeURIComponent(`Hello, I'm interested in "${l.title}" (${naira(l.price)}).${pageUrl ? `\n${pageUrl}` : ""}`)}` : null;

  return (
    <div className={cn(WRAP, "pt-8 @3xl:pt-12")}>
      <Crumbs items={[{ label: "Shop", href: links.products() }, { label: l.category.name, href: links.products({ category: l.category.slug }) }, { label: l.title }]} />

      <div className="mt-8 grid gap-10 @5xl:grid-cols-[1.15fr_1fr] @5xl:gap-16">
        <div className="grid gap-3 @3xl:grid-cols-[72px_1fr] @3xl:gap-4">
          <div className="order-2 flex gap-2 overflow-x-auto @3xl:order-1 @3xl:flex-col [scrollbar-width:none]">
            {photos.length > 1
              ? photos.map((ph, i) => (
                  <button key={ph.url ?? i} type="button" onClick={() => setShown(i)} aria-label={`Photo ${i + 1}`} className={cn("shrink-0 overflow-hidden rounded-[var(--rz-r-sm)] border", shown === i ? "border-[var(--sh-ink)]" : "border-transparent opacity-70 hover:opacity-100")}>
                    <Photo src={ph.url} className="h-20 w-16 @3xl:h-[88px] @3xl:w-[72px]" />
                  </button>
                ))
              : null}
          </div>
          <div className="order-1 @3xl:order-2">
            <Photo src={photos[shown]?.url} alt={l.title} className="aspect-[4/5] w-full rounded-[var(--rz-r-lg)] bg-[var(--sh-soft)]" />
          </div>
        </div>

        <div className="@5xl:sticky @5xl:top-32 @5xl:self-start">
          <p className={cn(label, "text-[11px] text-[var(--sh-muted)]")}>{l.brand ?? l.category.name}</p>
          <h1 className={cn(head, "mt-4 text-[40px] leading-[1.02] @3xl:text-[56px]")}>{l.title}</h1>
          <p className="mt-5 text-[22px] font-semibold tabular-nums">{naira(l.price)}</p>
          {l.isNegotiable ? <p className="mt-1 text-[14px] text-[var(--sh-muted)]">Price can be discussed</p> : null}

          {l.highlights.length ? (
            <ul className="mt-6 flex flex-wrap gap-2">
              {l.highlights.map((h) => (
                <li key={h} className="border border-[var(--sh-line)] px-3 py-1.5 text-[13px]">
                  {h}
                </li>
              ))}
            </ul>
          ) : null}

          {product.soldOut ? (
            <p className={cn(label, "mt-8 text-[12px]")}>Sold out</p>
          ) : canBuy ? (
            <div className="mt-8 space-y-3">
              <div className="flex gap-3">
                <Stepper value={qty} max={max} onChange={(n) => setQty(Math.max(1, Math.min(max, n)))} big />
                <button
                  type="button"
                  disabled={!cart && !framed}
                  onClick={() => {
                    cart?.add(l.id, qty);
                    openBag();
                  }}
                  className={cn(btn("solid"), "flex-1")}
                >
                  Add to bag
                </button>
              </div>
              <a href={cart ? checkoutHref([{ id: l.id, quantity: qty }]) : undefined} className={cn(btn("outline"), "w-full")}>
                Buy it now
              </a>
              {product.stock > 0 && product.stock <= 5 ? <p className="text-[13px] text-[var(--sh-muted)]">Only {product.stock} left</p> : null}
            </div>
          ) : null}

          {ask ? (
            <a href={ask} target="_blank" rel="noopener noreferrer" className={cn(label, "mt-4 flex h-12 items-center justify-center gap-2 text-[11px] hover:opacity-70")}>
              <Icon name="whatsapp" className="h-5 w-5" />
              Ask about this on WhatsApp
            </a>
          ) : null}

          <div className="mt-8 flex items-start gap-3 bg-[var(--sh-soft)] px-5 py-4 text-[14px] leading-relaxed">
            <Icon name="shield" className="mt-0.5 h-5 w-5 shrink-0" />
            <span>Pay through Rezlify: your money is held safely and only released when your order arrives.</span>
          </div>

          <div className="mt-10 divide-y divide-[var(--sh-line)] border-y border-[var(--sh-line)]">
            {l.description ? (
              <details open className="group py-5">
                <summary className={cn(label, "flex cursor-pointer list-none items-center justify-between text-[11px]")}>
                  Details <span className="text-[20px] leading-none transition group-open:rotate-45">+</span>
                </summary>
                <p className="mt-4 whitespace-pre-line text-[15px] leading-[1.75] text-[var(--sh-muted)]">{l.description}</p>
              </details>
            ) : null}
            {l.specs.length ? (
              <details className="group py-5">
                <summary className={cn(label, "flex cursor-pointer list-none items-center justify-between text-[11px]")}>
                  Specifications <span className="text-[20px] leading-none transition group-open:rotate-45">+</span>
                </summary>
                <dl className="mt-4 grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-[15px]">
                  {l.specs.map((s) => (
                    <div key={s.label} className="contents">
                      <dt className="text-[var(--sh-muted)]">{s.label}</dt>
                      <dd>{s.value}</dd>
                    </div>
                  ))}
                </dl>
              </details>
            ) : null}
            <details className="group py-5">
              <summary className={cn(label, "flex cursor-pointer list-none items-center justify-between text-[11px]")}>
                Delivery <span className="text-[20px] leading-none transition group-open:rotate-45">+</span>
              </summary>
              <p className="mt-4 text-[15px] leading-[1.75] text-[var(--sh-muted)]">
                {l.deliveryOptions.includes("seller_delivery") ? "We deliver to you. " : ""}
                {l.deliveryOptions.includes("meetup") ? "You can also pick it up in person. " : ""}
                Sent from {l.location.city}, {l.location.state}.
              </p>
            </details>
          </div>
        </div>
      </div>

      {product.related.length ? (
        <section className="pt-24 @3xl:pt-32">
          <h2 className={cn(head, "mb-10 text-[40px] leading-none @3xl:text-[56px]")}>You may also like</h2>
          <div className="grid grid-cols-2 gap-x-4 gap-y-10 @3xl:gap-x-8 @5xl:grid-cols-4">
            {product.related.slice(0, 4).map((r) => (
              <ProductCard key={r.id} item={r} />
            ))}
          </div>
        </section>
      ) : null}
    </div>
  );
}

/* --------------------------------- policies -------------------------------- */

export function PolicyPage({ policy }: { policy: PolicyKey }) {
  const { c } = useShop();
  const text = c.store?.policyText?.[policy] ?? c.store?.policies?.[policy] ?? "";
  return (
    <div className={cn(WRAP, "max-w-[820px] pt-10 @3xl:pt-14")}>
      <Crumbs items={[{ label: POLICY_TITLES[policy] }]} />
      <h1 className={cn(head, "mt-8 text-[48px] leading-none @3xl:text-[72px]")}>{POLICY_TITLES[policy]}</h1>
      <div className="mt-10 whitespace-pre-line text-[16px] leading-[1.8] text-[var(--sh-muted)]">{text}</div>
    </div>
  );
}

/* ---------------------------------- track ---------------------------------- */

/** Orders live on the buyer's Rezlify account (they paid there), so this points them to it. */
export function TrackPage() {
  const { rezlify, c } = useShop();
  const wa = c.contact.whatsapp;
  const intl = (n: string) => {
    const d = n.replace(/\D/g, "");
    return d.startsWith("0") ? `234${d.slice(1)}` : d;
  };
  return (
    <div className={cn(WRAP, "max-w-[720px] pt-10 text-center @3xl:pt-14")}>
      <Crumbs items={[{ label: "Track an order" }]} />
      <h1 className={cn(head, "mt-10 text-[48px] leading-none @3xl:text-[72px]")}>Track your order</h1>
      <p className="mx-auto mt-6 max-w-md text-[17px] leading-relaxed text-[var(--sh-muted)]">Your orders, their status and your delivery code are in your Rezlify account, where you paid.</p>
      <div className="mt-10 flex flex-wrap justify-center gap-3">
        <a href={`${rezlify}/account/orders`} className={btn("solid")}>
          See my orders
        </a>
        {wa ? (
          <a href={`https://wa.me/${intl(wa)}`} target="_blank" rel="noopener noreferrer" className={btn("outline")}>
            Ask us on WhatsApp
          </a>
        ) : null}
      </div>
    </div>
  );
}
