"use client";

import { useState } from "react";

/** Share the shop page on WhatsApp, or copy its link. */
export function ShopShare({ name, url }: { name: string; url: string }) {
  const [copied, setCopied] = useState(false);

  const whatsapp = () => {
    window.open(`https://wa.me/?text=${encodeURIComponent(`${name} on Rezlify\n${url}`)}`, "_blank", "noopener,noreferrer");
  };

  const copy = async () => {
    try {
      if (navigator.share) {
        await navigator.share({ title: name, url });
        return;
      }
      await navigator.clipboard.writeText(url);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch {
      // Closed the share sheet, or copying isn't allowed: nothing to do.
    }
  };

  const btn = "inline-flex h-11 items-center justify-center gap-2 rounded-[10px] border border-line-strong bg-card px-4 text-sm font-semibold text-ink transition-colors hover:bg-sand";

  return (
    <>
      <button type="button" onClick={whatsapp} className={btn}>
        <svg viewBox="0 0 24 24" className="h-4 w-4" fill="currentColor" aria-hidden>
          <path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2Zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 2.9 2.9 0 0 0-.9 2.2 5.1 5.1 0 0 0 1 2.7 11.7 11.7 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6a2.7 2.7 0 0 0 1.8-1.3 2.2 2.2 0 0 0 .2-1.3c-.1-.1-.3-.2-.5-.3Z" />
        </svg>
        Share
      </button>
      <button type="button" onClick={() => void copy()} className={btn}>
        <svg viewBox="0 0 24 24" className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
          <path d="M10 14a4 4 0 0 0 5.66 0l3-3a4 4 0 0 0-5.66-5.66l-1 1M14 10a4 4 0 0 0-5.66 0l-3 3a4 4 0 0 0 5.66 5.66l1-1" />
        </svg>
        {copied ? "Link copied" : "Copy link"}
      </button>
    </>
  );
}
