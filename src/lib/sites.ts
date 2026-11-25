import type { SiteBrand } from "@/lib/brand-mark";
import type { TradeForm } from "@/lib/bookings";
import type { ListingDetail, ListingSummary } from "@/lib/types";

/**
 * Business webpages (name.rezlify.com): types and calls for the builder.
 * The page's content (services, portfolio, reviews…) comes from the business page;
 * a store's shelves and its products page from /api/sites/{name}/store and /products.
 */

export type SiteType = "store" | "business" | "portfolio";

/** A store's shelves, filled from its live products. */
export type StoreShelf = "featured" | "new" | "hot" | "deals" | "buynow" | "popular";

export type SiteSection =
  | "categories"
  | StoreShelf
  | "about"
  | "highlights"
  | "products"
  | "services"
  | "packages"
  | "offerings"
  | "portfolio"
  | "gallery"
  | "lawyer"
  | "testimonials"
  | "reviews"
  | "faq"
  | "cta"
  | "contact"
  /** The section library: how it works, areas served, a request form. */
  | "steps"
  | "areas"
  | "request"
  /** A store's own section: "col:{id}". */
  | `col:${string}`;

export type SiteHighlight = { value: string; label: string };
export type SiteOffering = { title: string; description: string | null; price: number | null; from: boolean };
export type SiteTestimonial = {
  name: string;
  role: string | null;
  quote: string;
  /** Storage path of an uploaded photo (sent back when saving). */
  photo: string | null;
  photoUrl?: string | null;
  rating: number | null;
  /** From the API: { network, url }. While editing, url holds whatever they typed (handle or link). */
  social: { network: SocialKey; url: string | null } | null;
};
export type SiteFaq = { q: string; a: string };
export type SiteStep = { title: string; text: string | null };
/** Sections filled from the business's profile that the owner can choose items for. */
export type PickKey = "products" | "portfolio" | "packages" | "reviews" | "services";
export type StockPhoto = { id: number; url: string | null; alt: string | null };
/** A photo placed on the page: a business photo (ref is its id) or one uploaded for the page (ref is its path). x/y: the point kept in view, in %. */
export type SiteImage = { kind: "shop" | "upload" | "stock"; ref: string; x: number; y: number; url?: string | null };
/** How a job reaches the business: we pick up, you drop off, we come to you. */
export type Handover = "pickup" | "dropoff" | "home";
export type PriceItem = { name: string; price: number | null; unit: string | null };
/** "Order by item" on the request form: the owner's price list (laundry, tailoring, cleaning…). */
export type PriceList = { on: boolean; dates: boolean; handover: Handover[]; groups: { name: string | null; items: PriceItem[] }[] };
export type SiteTemplate = "svc-clean" | "svc-bold" | "svc-booking" | "shop-atelier" | "shop-market";
export type SiteCta = { title: string; text: string | null; button: "whatsapp" | "book" | "shop" | "call" };
export type SocialKey = "instagram" | "tiktok" | "facebook" | "x" | "youtube" | "linkedin";

export type SiteContent = {
  type: SiteType;
  /** grid: the hero's grid background; strip: the moving strip under the hero. */
  theme: { color: string; mode: "light" | "dark"; layout: "classic" | "bold" | "minimal"; grid: boolean; strip: boolean; accent?: string } & Partial<SiteStyle>;
  /** The quick action button (WhatsApp by default). */
  quickAction?: QuickAction;
  headline: string | null;
  about: string | null;
  heroPhotoId: number | null;
  heroPhotoUrl?: string | null;
  /** design: how the section is drawn (none: the template's choice). */
  sections: { key: SiteSection; on: boolean; design?: string }[];
  /** A full design for a kind of business (null: the classic looks). */
  template?: SiteTemplate | null;
  /** How the top of the page is drawn (null: the template's choice). */
  heroDesign?: string | null;
  /** Short trust lines under the top of the page ("Licensed and insured"). */
  badges?: string[];
  priceList?: PriceList | null;
  /** Each of their trades' own questions for the request form, by trade (from the API, read-only). */
  requestForms?: Record<string, TradeForm>;
  /** How it works, in up to 4 steps. */
  steps?: SiteStep[];
  /** Areas served. */
  areas?: string[];
  /** Photos placed on a template, by spot (hero, hero2, hero3, about, offer0..offer7). */
  images?: Record<string, SiteImage>;
  /** Stock photos for their trade (templates use them until the owner adds their own). */
  stockPhotos?: StockPhoto[];
  /** What shows in the sections filled from the profile, in the owner's order (missing: automatic). */
  picks?: Partial<Record<PickKey, (string | number)[]>>;
  /** Chosen products and reviews, ready to show. */
  picked?: { products?: import("@/lib/types").ListingSummary[]; reviews?: import("@/lib/reviews").Review[] };
  /** Words on a template the owner changed by clicking them ("offerings/title"); null hides them. */
  texts?: Record<string, string | null>;
  /** How much the top photo is darkened behind the words (0 to 85; null: the template's). */
  heroShade?: number | null;
  /** Store: up to 8 products picked by hand (listing ids). */
  featured: string[];
  /** Store: the "Under ₦X" shelf, in naira (null: no shelf). */
  dealsUnder: number | null;
  /** Store: sections of their own (in the page order as "col:{id}"). */
  collections?: StoreCollection[];
  highlights: SiteHighlight[];
  offerings: SiteOffering[];
  gallery: number[];
  galleryPhotos?: { id: number; url: string | null; width: number | null; height: number | null }[];
  testimonials: SiteTestimonial[];
  faq: SiteFaq[];
  cta: SiteCta | null;
  contact: { whatsapp: string | null; phone: string | null; email: string | null; hours: string | null; showAddress: boolean };
  socials: Record<SocialKey, string | null>;
  seo: { title: string | null; description: string | null };
  store?: StoreSettings;
  /** The page's own logo (in the header) and tab icon. */
  brand?: SiteBrand;
  /** A business page's look. */
  business?: { look: BusinessLook };
  /** A portfolio's look. */
  portfolio?: { look: PortfolioLook };
};

export type { SiteBrand } from "@/lib/brand-mark";
import type { QuickAction, QuickActionKind, SiteStyle } from "@/lib/site-style";
export type { QuickAction, SiteStyle } from "@/lib/site-style";


export type StoreLook = "boutique" | "mega" | "minimal";
export type BusinessLook = "professional" | "bold" | "friendly";
export type PortfolioLook = "studio" | "showcase" | "editorial";
export type CollectionStyle = "grid" | "carousel" | "banner" | "spotlight";
export type StoreCollection = {
  id: string;
  title: string;
  text: string | null;
  style: CollectionStyle;
  /** Banner: an uploaded photo (storage path; photoUrl from the API). */
  photo: string | null;
  photoUrl?: string | null;
  button: string | null;
  /** Listing ids, in the order chosen. */
  products: string[];
};
export type PolicyKey = "shipping" | "returns" | "privacy" | "terms";
export const POLICY_TITLES: Record<PolicyKey, string> = { shipping: "Shipping Policy", returns: "Returns & Refunds", privacy: "Privacy Policy", terms: "Terms of Service" };
/** Where a banner or the announcement goes: products, buynow, deals, category:slug, product:id. */
export type StoreLink = string | null;
export type StoreBanner = { photo: string; photoUrl?: string | null; title: string | null; text: string | null; button: string | null; link: StoreLink };
export type StoreSettings = {
  look: StoreLook;
  announcement: { text: string; link: StoreLink } | null;
  banners: StoreBanner[];
  policies: Record<PolicyKey, string | null>;
  /** What the policy pages show: their own words, or starter text. */
  policyText?: Record<PolicyKey, string>;
};

export type SiteState =
  | "draft"
  | "in_review"
  | "changes_needed"
  | "approved_awaiting_payment"
  | "live"
  | "live_changes_in_review"
  | "expired"
  | "suspended";

export type SiteOptions = {
  colors: { key: string; hex: string }[];
  modes: ("light" | "dark")[];
  layouts: ("classic" | "bold" | "minimal")[];
  types: SiteType[];
  autoType: SiteType;
  sections: SiteSection[];
  sectionsByType: Record<SiteType, SiteSection[]>;
  /** Their products on sale now, to pick the featured ones from. */
  listings: { id: string; title: string; price: number; photoUrl: string | null }[];
  socials: SocialKey[];
  photos: { id: number; url: string | null }[];
  /** Stock photos for their trade, for the photo picker. */
  stockPhotos?: StockPhoto[];
  nameRules: { min: number; max: number; holdHours: number };
  limits: { highlights: number; offerings: number; gallery: number; testimonials: number; faq: number; featured: number; banners?: number; steps?: number; areas?: number; badges?: number };
  storeLooks?: StoreLook[];
  businessLooks?: BusinessLook[];
  portfolioLooks?: PortfolioLook[];
  collectionStyles?: CollectionStyle[];
  collectionLimits?: { sections: number; products: number };
  /** Categories the store sells in (for banners). */
  categories?: { slug: string; name: string }[];
  ctaButtons: SiteCta["button"][];
  /** Style choices ("auto" keeps the template's own). */
  style?: { fonts: SiteStyle["font"][]; corners: SiteStyle["corners"][]; buttons: SiteStyle["buttons"][]; textures: SiteStyle["texture"][]; spacings: SiteStyle["spacing"][] };
  quickActions?: QuickActionKind[];
  templates?: SiteTemplate[];
  /** Their Rezlify reviews with words, to choose which to feature. */
  reviews?: { id: number; rating: number; comment: string; name: string; trade: string | null }[];
  pickLimits?: Record<PickKey, number>;
  /** "Write my website with AI" is on. */
  aiWrite?: boolean;
  /** The designs each section can be drawn in ("top" is the top of the page). */
  sectionDesigns?: Record<string, string[]>;
  domain: string;
};

/** A request a customer sent from the website's request form. */
export type SiteLead = {
  id: number;
  service: string | null;
  name: string;
  phone: string;
  area: string | null;
  details: string | null;
  /** The trade the request was for, and its own questions' answers. */
  trade: string | null;
  answers: { key: string; label: string; value: string | number }[];
  /** The customer's photos. */
  photos: string[];
  /** Order by item: what they counted, priced from the price list when they sent it. */
  items: { group: string | null; name: string; qty: number; price: number | null; unit: string | null }[] | null;
  estimate: number | null;
  /** Some items had no price, so the estimate is only part of it. */
  estimatePartial: boolean;
  handover: Handover | null;
  handoverLabel: string | null;
  wantedOn: string | null;
  status: "new" | "contacted" | "won" | "lost" | "spam";
  read: boolean;
  createdAt: string | null;
};
export type LeadFilter = "open" | SiteLead["status"];
export type LeadList = { data: SiteLead[]; meta: { page: number; lastPage: number; counts: Record<LeadFilter, number>; unread: number } };

export const fetchSiteLeads = (status: LeadFilter, page = 1) => call<LeadList>(`/api/me/site/requests?status=${status}&page=${page}`);
export const updateSiteLead = (id: number, patch: { status?: SiteLead["status"]; read?: boolean }) =>
  call<{ data: SiteLead }>(`/api/me/site/requests/${id}`, { method: "PATCH", body: JSON.stringify(patch) });

/** A customer's request from a business website (live websites only). */
export type SiteRequestBody = {
  service: string | null;
  name: string;
  phone: string;
  area: string | null;
  details: string | null;
  website: string;
  items?: { group: string | null; name: string; qty: number }[];
  handover?: Handover | null;
  date?: string | null;
  /** The trade's own questions. */
  trade?: string | null;
  answers?: Record<string, string>;
};

/** A request from the website's form. With photos it goes as multipart (the fields in one "payload"). */
export async function sendSiteRequest(name: string, body: SiteRequestBody, photos: File[] = []): Promise<{ message: string }> {
  const url = `/api/sites/${encodeURIComponent(name)}/requests`;
  if (!photos.length) return call<{ message: string }>(url, { method: "POST", body: JSON.stringify(body) });
  const data = new FormData();
  data.set("payload", JSON.stringify(body));
  photos.forEach((f) => data.append("photos[]", f));
  let res: Response;
  try {
    res = await fetch(url, { method: "POST", body: data, headers: { Accept: "application/json" } });
  } catch {
    throw new SiteError("No internet connection. Please check and try again.", 0);
  }
  const out = await res.json().catch(() => ({}));
  if (!res.ok) {
    const errors: Record<string, string[]> = out?.errors ?? {};
    if (res.status === 413) throw new SiteError("Those photos are too big together. Try fewer photos.", 413);
    throw new SiteError(Object.values(errors)[0]?.[0] ?? out?.message ?? "We couldn't send your request. Please try again.", res.status, errors);
  }
  return out as { message: string };
}

export type MySite = {
  /** Requests from the website's form not opened yet. */
  unreadRequests?: number;
  id: string;
  state: SiteState;
  name: string | null;
  url: string | null;
  nameHeldUntil: string | null;
  requestedName: string | null;
  previousName: string | null;
  /** Their held name, released after 12 hours without sending for review (they can take it back if it's free). */
  releasedName?: string | null;
  draft: SiteContent;
  published: SiteContent | null;
  hasUnsubmittedChanges: boolean;
  review: { status: "none" | "in_review" | "rejected"; note: string | null; submittedAt: string | null; reviewedAt: string | null };
  live: boolean;
  publishedAt: string | null;
  paidUntil: string | null;
  suspended: { reason: string | null } | null;
  /** Their own domain (connected once DNS works). */
  domain?: { name: string; connected: boolean } | null;
  payment: {
    feeNaira: number;
    periodMonths: number;
    reference: string;
    bank: { name: string; accountNumber: string; accountName: string } | null;
    canPay: boolean;
    pending: { requestedAt: string; payerName: string | null; amountNaira: number } | null;
    lastDeclined: { reason: string | null } | null;
  };
  options: SiteOptions;
};

export type MySiteResponse = {
  data: MySite | null;
  options: SiteOptions;
  open: boolean;
  price: { feeNaira: number; periodMonths: number };
};

/** The public page (GET /api/sites/{name}). */
export type SitePublic = {
  name: string;
  mode: "live" | "preview";
  isLive: boolean;
  /** A shared preview link: when it stops working. */
  previewExpiresAt?: string | null;
  /** Opened with a staff review link: the version waiting for review. */
  reviewing?: boolean;
  /** Their own domain, once it works. */
  customDomain?: string | null;
  content: SiteContent;
  shop: {
    slug: string;
    name: string;
    kind: string;
    logoUrl: string | null;
    place: string;
    address: string | null;
    isVerified: boolean;
    isBusinessVerified: boolean;
  };
  rezlifyUrl: string;
};

/** GET /api/sites/{name}/store: a store's shelves (only the ones switched on). */
export type StoreFeed = {
  shelves: Partial<Record<StoreShelf, ListingSummary[]>>;
  dealsUnder: number | null;
  categories: { slug: string; name: string; count: number; photoUrl: string | null }[];
  /** Their own sections' products (still on sale, in their order), by section id. */
  collections?: Record<string, ListingSummary[]>;
  /** Every category the store sells in, for its menu. */
  menu?: { slug: string; name: string; count: number; photoUrl: string | null }[];
  total: number;
};

/** GET /api/sites/{name}/products: one page of a store's products. */
export type StoreProducts = {
  data: ListingSummary[];
  meta: { current_page: number; last_page: number; total: number; per_page: number };
  categories: StoreFeed["categories"];
};

/** GET /api/sites/{name}/products/{id}: one product on a store. */
export type StoreProductPage = { data: ListingDetail; soldOut: boolean; stock: number; related: ListingSummary[] };

export type ProductQuery = { q?: string; category?: string; sort?: string; buy_now?: string; page?: string };

export const PRODUCT_SORTS = [
  ["newest", "Newest"],
  ["price_asc", "Price: low to high"],
  ["price_desc", "Price: high to low"],
  ["popular", "Most viewed"],
  ["hot", "Most asked about"],
] as const;

/** A section's name in the builder (a store's own sections use the name they gave it). */
export function sectionName(key: SiteSection, content?: Pick<SiteContent, "collections">): string {
  if (key.startsWith("col:")) return content?.collections?.find((c) => `col:${c.id}` === key)?.title || "Your section";
  return sectionLabel[key as Exclude<SiteSection, `col:${string}`>] ?? key;
}

export const sectionLabel: Record<Exclude<SiteSection, `col:${string}`>, string> = {
  categories: "Shop by category",
  featured: "Featured",
  new: "New arrivals",
  hot: "Hot this week",
  deals: "Under ₦ deals",
  buynow: "Buy now",
  popular: "Most viewed",
  about: "About",
  highlights: "Highlights",
  products: "Products",
  services: "Services",
  packages: "Packages",
  offerings: "What we offer",
  portfolio: "Portfolio",
  gallery: "Gallery",
  lawyer: "Practice",
  testimonials: "Testimonials",
  reviews: "Rezlify reviews",
  faq: "Questions",
  cta: "Closing band",
  contact: "Contact",
  steps: "How it works",
  areas: "Areas we cover",
  request: "Request form",
};

export const socialLabel: Record<SocialKey, string> = {
  instagram: "Instagram",
  tiktok: "TikTok",
  facebook: "Facebook",
  x: "X (Twitter)",
  youtube: "YouTube",
  linkedin: "LinkedIn",
};

export class SiteError extends Error {
  constructor(
    message: string,
    public status: number,
    public errors: Record<string, string[]> = {},
  ) {
    super(message);
  }
}

async function call<T>(url: string, init?: RequestInit): Promise<T> {
  let res: Response;
  try {
    res = await fetch(url, { ...init, headers: { Accept: "application/json", "Content-Type": "application/json", ...init?.headers }, cache: "no-store" });
  } catch {
    throw new SiteError("No internet connection. Please check and try again.", 0);
  }
  const body = await res.json().catch(() => ({}));
  if (!res.ok) {
    const errors: Record<string, string[]> = body?.errors ?? {};
    if (res.status === 429) throw new SiteError("That's a lot of changes at once. Wait a minute, then try again; your work is kept.", 429);
    throw new SiteError(Object.values(errors)[0]?.[0] ?? body?.message ?? "Something went wrong. Please try again.", res.status, errors);
  }
  return body as T;
}


/** The parts "Write my website with AI" can write, in preview order. */
export const WRITE_PARTS = ["headline", "intro", "about", "badges", "offerings", "details", "steps", "faq", "cta", "seo"] as const;
export type WritePart = (typeof WRITE_PARTS)[number];
export type WriteTone = "friendly" | "professional" | "bold";
export type WriteAnswers = { different?: string; customers?: string; tone?: WriteTone };
/** What the AI wrote. Only the parts asked for are there. Nothing is saved until the owner uses it. */
export type SiteDraftWords = Partial<{
  headline: string;
  intro: string;
  about: string;
  badges: string[];
  offerings: { title: string; description: string | null }[];
  /** The text on each service's own page, by service title. */
  details: { title: string; text: string }[];
  steps: SiteStep[];
  faq: SiteFaq[];
  cta: { title: string; text: string | null };
  seo: { title?: string; description?: string };
}>;

type Saved = { data: MySite; message: string };

export const fetchMySite = () => call<MySiteResponse>("/api/me/site");
export const startSite = (name: string) => call<Saved>("/api/me/site", { method: "POST", body: JSON.stringify({ name }) });
/** Saves the draft. Testimonials' social links go as { network, handle } (a handle or a link). */
export const saveSite = (draft: Record<string, unknown>) => call<Saved>("/api/me/site", { method: "PUT", body: JSON.stringify(draft) });
export const renameSite = (name: string) => call<Saved>("/api/me/site/name", { method: "PATCH", body: JSON.stringify({ name }) });
export const submitSite = () => call<Saved>("/api/me/site/submit", { method: "POST", body: "{}" });
export const sitePreviewLink = () => call<{ url: string; expiresAt: string; message: string }>("/api/me/site/preview-link", { method: "POST", body: "{}" });
/** Drafts the website's words with AI (takes up to a minute). Nothing is saved. */
/** services: the titles of the services on the website now (for their own pages' text). */
export const writeSite = (answers: WriteAnswers, parts?: WritePart[], services?: string[]) =>
  call<{ data: SiteDraftWords; left: number }>("/api/me/site/write", { method: "POST", body: JSON.stringify({ answers, ...(parts ? { parts } : {}), ...(services?.length ? { services } : {}) }) });
export type RewriteHow = "rewrite" | "shorter" | "friendlier" | "professional" | "pidgin";
/** The AI buttons on one piece of text: a new version to keep or throw away. Nothing is saved. */
export const rewriteSiteText = (body: { text: string; how: RewriteHow; max: number; where?: string }) =>
  call<{ data: { text: string }; left: number }>("/api/me/site/rewrite", { method: "POST", body: JSON.stringify(body) });
export const paySite = (body: { payer_name?: string; note?: string }) => call<Saved>("/api/me/site/payment", { method: "POST", body: JSON.stringify(body) });
/** A photo for the page (a testimonial's face): stored, then saved in the draft by its path. */
/** kind "icon": a browser-tab icon (kept small). */
export async function uploadSitePhoto(file: File, kind: "photo" | "icon" | "wide" = "photo"): Promise<{ path: string; url: string }> {
  const data = new FormData();
  data.set("photo", file);
  if (kind !== "photo") data.set("kind", kind);
  let res: Response;
  try {
    res = await fetch("/api/me/site/photos", { method: "POST", body: data, headers: { Accept: "application/json" } });
  } catch {
    throw new SiteError("No internet connection. Please check and try again.", 0);
  }
  const body = await res.json().catch(() => ({}));
  if (!res.ok) {
    const errors: Record<string, string[]> = body?.errors ?? {};
    throw new SiteError(Object.values(errors)[0]?.[0] ?? body?.message ?? "We couldn't upload that photo.", res.status, errors);
  }
  return body as { path: string; url: string };
}

/** The store's shelves as the signed-in owner sees their draft (for the builder's preview). */
export const fetchSiteStore = (name: string) => call<StoreFeed>(`/api/sites/${encodeURIComponent(name)}/store`);

/** Their own domain: where it stands and the DNS records to add. */
export type SiteDomain = {
  available: boolean;
  domain: string | null;
  state: "none" | "waiting" | "connected" | "unknown";
  records: { type: string; name: string; value: string; purpose: string }[];
  live: boolean;
  url?: string;
  connectedAt?: string | null;
};
export const fetchSiteDomain = () => call<{ data: SiteDomain }>("/api/me/site/domain");
export const connectSiteDomain = (domain: string) => call<{ data: SiteDomain; message?: string }>("/api/me/site/domain", { method: "PUT", body: JSON.stringify({ domain }) });
export const removeSiteDomain = () => call<{ data: SiteDomain; message?: string }>("/api/me/site/domain", { method: "DELETE" });

export const checkSiteName = (name: string) =>
  call<{ name: string; available: boolean; reason: string | null }>(`/api/sites/name-check?name=${encodeURIComponent(name)}`);

/** What the owner sees about where their page is. */
export const stateLabel: Record<SiteState, { text: string; tone: "wait" | "good" | "off" }> = {
  draft: { text: "Draft", tone: "off" },
  in_review: { text: "Being reviewed", tone: "wait" },
  changes_needed: { text: "Changes needed", tone: "wait" },
  approved_awaiting_payment: { text: "Approved, pay to go live", tone: "wait" },
  live: { text: "Live", tone: "good" },
  live_changes_in_review: { text: "Live, changes being reviewed", tone: "good" },
  expired: { text: "Offline, renew to go live", tone: "off" },
  suspended: { text: "Suspended", tone: "off" },
};
