import { cn } from "@/lib/utils";

const shield = "M12 3 4.5 6v5.5c0 4.6 3.1 8.4 7.5 9.5 4.4-1.1 7.5-4.9 7.5-9.5V6L12 3Z";

/** The black "Business" pill shown on approved businesses and their ads. */
export function BusinessBadge({ size = "md", className }: { size?: "sm" | "md"; className?: string }) {
  return (
    <span
      className={cn(
        "inline-flex shrink-0 items-center gap-1 rounded-full bg-ink font-bold text-white",
        size === "sm" ? "px-1.5 py-[1px] text-[10px]" : "px-2.5 py-1 text-xs",
        className,
      )}
    >
      <svg viewBox="0 0 24 24" className={size === "sm" ? "h-2.5 w-2.5" : "h-3.5 w-3.5"} fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinejoin="round" aria-hidden>
        <path d={shield} />
      </svg>
      Business
    </span>
  );
}

/** Shown when our team has checked the business's CAC certificate. */
export function CacBadge({ className }: { className?: string }) {
  return (
    <span className={cn("inline-flex shrink-0 items-center gap-1 rounded-full bg-brand-50 px-2.5 py-1 text-xs font-bold text-brand-700", className)}>
      <svg viewBox="0 0 24 24" className="h-3.5 w-3.5" fill="none" stroke="currentColor" strokeWidth="2.6" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
        <path d="m5 12.5 4.5 4.5L19 7.5" />
      </svg>
      CAC registered
    </span>
  );
}
