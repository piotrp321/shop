"use client";

import { StarIcon } from "lucide-react";
import { type FormEvent, useEffect, useId, useLayoutEffect, useRef, useState } from "react";
import { loadOwnReview, type OwnReview, saveOwnReview } from "@/api/client";
import { loginHref } from "@/account/order-format";
import { BLOCKED_FIELD, blockedRadio } from "@/components/LockableFields";
import { useSiteSwitches } from "@/components/SiteSwitches";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { cn } from "@/lib/utils";
import { OWN_REVIEW_STATUS, REVIEW_BODY_LIMIT } from "./format";
import { REVIEWS_ANCHOR } from "./RatingLink";

const LOAD_FAILED = "Nie udało się wczytać Twojej opinii. Spróbuj ponownie.";
const SAVE_FAILED = "Nie udało się zapisać opinii. Spróbuj ponownie.";
const STAR_WORDS = ["gwiazdka", "gwiazdki", "gwiazdki", "gwiazdki", "gwiazdek"] as const;
const STATUS_BADGES = { pending: "fade-primary", approved: "fade-success", rejected: "fade-dark" } as const;

type Field = "rating" | "body";
type Phase =
  | { kind: "loading" }
  | { kind: "signed_out"; login: string }
  | { kind: "failed" }
  | { kind: "ready"; eligible: boolean; review: OwnReview | null };
/** The login brings the customer back to the reviews of this product. Only in the browser. */
const signedOut = () => ({ kind: "signed_out", login: loginHref(`${window.location.pathname}#${REVIEWS_ANCHOR}`) }) as const;

/** What the last save came to; the focus goes to it. */
type Notice = { kind: "success" | "error"; text: string };

/**
 * The review of the signed-in customer under the summary of the ratings, loaded in the browser through the store's
 * `/api/reviews/<productId>` (the HTML of the page is the same for everyone). A guest is invited to log in (and comes
 * back to the reviews), a customer without a delivered order with the product is told who may review, a customer who
 * may gets the form: the rating as a group of five radios drawn as stars, an optional text with a counter, and, with a
 * review already, its status („Oczekuje na moderację”, „Opublikowana”, „Odrzucona”). Every save waits for moderation
 * again. The fields are locked while the save runs; the focus goes to the result or, after a 422, to the first wrong
 * field. Without customer accounts (the switch of the deployment) there is nothing here.
 */
export function ReviewForm({ productId }: { productId: string }) {
  const { customerAccounts } = useSiteSwitches();
  const ids = useId();
  const [phase, setPhase] = useState<Phase>({ kind: "loading" });
  const [attempt, setAttempt] = useState(0);
  const [rating, setRating] = useState<number | null>(null);
  const [body, setBody] = useState("");
  const [errors, setErrors] = useState<Partial<Record<Field, string>>>({});
  const [notice, setNotice] = useState<Notice | null>(null);
  const [busy, setBusy] = useState(false);
  const focusTarget = useRef<string | null>(null);
  // A second submit before the render of the lock sends nothing.
  const running = useRef(false);
  const id = (part: string) => `${ids}-${part}`;

  useEffect(() => {
    if (!customerAccounts) return;
    let active = true;
    void loadOwnReview(productId).then((result) => {
      if (!active) return;
      if (result.status === "ok") {
        const { eligible, review } = result.data;
        setRating(review?.rating ?? null);
        setBody(review?.body ?? "");
        setPhase({ kind: "ready", eligible, review });
      } else if (result.status === "unauthorized") {
        setPhase(signedOut());
      } else {
        setPhase({ kind: "failed" });
      }
    });
    return () => {
      active = false;
    };
  }, [productId, attempt, customerAccounts]);

  useLayoutEffect(() => {
    if (focusTarget.current === null) return;
    document.getElementById(focusTarget.current)?.focus();
    focusTarget.current = null;
  });

  if (!customerAccounts) return null;

  function show(next: Notice) {
    setNotice(next);
    focusTarget.current = id("notice");
  }

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (running.current) return;
    running.current = true;
    setBusy(true);
    setNotice(null);
    try {
      const result = await saveOwnReview(productId, { rating, body });
      if (result.status === "ok") {
        setRating(result.data.rating);
        setBody(result.data.body ?? "");
        setErrors({});
        setPhase({ kind: "ready", eligible: true, review: result.data });
        show({ kind: "success", text: "Dziękujemy! Opinia pojawi się w sklepie po moderacji." });
      } else if (result.status === "invalid") {
        const fieldErrors: Partial<Record<Field, string>> = {};
        for (const violation of result.violations) {
          const field = (["rating", "body"] as const).find((candidate) => candidate === violation.propertyPath);
          if (field && fieldErrors[field] === undefined) fieldErrors[field] = violation.title;
        }
        setErrors(fieldErrors);
        if (fieldErrors.rating) {
          focusTarget.current = id(`star-${rating ?? 1}`);
        } else if (fieldErrors.body) {
          focusTarget.current = id("body");
        } else {
          show({ kind: "error", text: result.detail ?? SAVE_FAILED });
        }
      } else if (result.status === "refused" || result.status === "rate_limited") {
        show({ kind: "error", text: result.detail ?? SAVE_FAILED });
      } else if (result.status === "unauthorized") {
        setPhase(signedOut());
      } else {
        show({ kind: "error", text: SAVE_FAILED });
      }
    } finally {
      running.current = false;
      setBusy(false);
    }
  }

  return (
    <section aria-labelledby={id("title")} data-testid="own-review" className="flex flex-col gap-4">
      <h3 id={id("title")} className="text-xl font-semibold tracking-tight">
        Twoja opinia
      </h3>
      {phase.kind === "loading" && <p className="text-soft-foreground">Wczytywanie…</p>}
      {phase.kind === "signed_out" && (
        <p className="text-soft-foreground">
          <a href={phase.login} className="text-link underline underline-offset-4">
            Zaloguj się
          </a>
          , aby ocenić kupiony produkt.
        </p>
      )}
      {phase.kind === "failed" && (
        <Alert variant="destructive" role="alert">
          <AlertDescription className="flex flex-col items-start gap-3">
            {LOAD_FAILED}
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                setPhase({ kind: "loading" });
                setAttempt((current) => current + 1);
              }}
            >
              Spróbuj ponownie
            </Button>
          </AlertDescription>
        </Alert>
      )}
      {phase.kind === "ready" && (
        <>
          {phase.review !== null && (
            <p className="flex flex-wrap items-center gap-2 text-ui">
              Status:
              <Badge data-testid="own-review-status" variant={STATUS_BADGES[phase.review.status]}>
                {OWN_REVIEW_STATUS[phase.review.status]}
              </Badge>
            </p>
          )}
          <div aria-live="polite" className="contents">
            {notice && (
              <Alert id={id("notice")} tabIndex={-1} role={notice.kind === "error" ? "alert" : "status"} variant={notice.kind === "error" ? "destructive" : "default"}>
                <AlertDescription>{notice.text}</AlertDescription>
              </Alert>
            )}
          </div>
          {phase.eligible ? (
            <form noValidate onSubmit={(event) => void save(event)} aria-busy={busy || undefined} className="flex flex-col gap-5">
              <fieldset aria-describedby={errors.rating ? id("rating-error") : undefined} aria-invalid={errors.rating ? true : undefined}>
                <legend className="mb-2 text-ui font-medium">Ocena</legend>
                <div className="flex gap-1">
                  {[1, 2, 3, 4, 5].map((value) => (
                    <label
                      key={value}
                      className={cn(
                        "cursor-pointer rounded-sm p-0.5 has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-ring has-focus-visible:outline-solid",
                        busy && "cursor-not-allowed",
                      )}
                    >
                      <input
                        id={id(`star-${value}`)}
                        type="radio"
                        name={id("rating")}
                        value={value}
                        checked={rating === value}
                        onChange={() => {
                          if (busy) return;
                          setRating(value);
                          setErrors((current) => ({ ...current, rating: undefined }));
                        }}
                        className="sr-only"
                        {...blockedRadio(busy)}
                      />
                      <StarIcon aria-hidden="true" className={cn("size-8", value <= (rating ?? 0) ? "fill-star text-star" : "text-input")} />
                      <span className="sr-only">
                        {value} {STAR_WORDS[value - 1]}
                      </span>
                    </label>
                  ))}
                </div>
                {errors.rating && (
                  <p id={id("rating-error")} className="mt-1.5 text-sm text-destructive">
                    {errors.rating}
                  </p>
                )}
              </fieldset>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor={id("body")}>Treść (opcjonalnie)</Label>
                <textarea
                  id={id("body")}
                  name="body"
                  rows={5}
                  value={body}
                  readOnly={busy}
                  aria-disabled={busy || undefined}
                  aria-invalid={errors.body ? true : undefined}
                  aria-describedby={cn(id("counter"), errors.body && id("body-error"))}
                  onChange={(event) => {
                    if (busy) return;
                    setBody(event.target.value);
                    setErrors((current) => ({ ...current, body: undefined }));
                  }}
                  className={cn(
                    "w-full rounded-md border border-input bg-card px-3.5 py-2.5 text-base text-foreground transition-colors placeholder:text-muted-foreground hover:border-foreground aria-invalid:border-2 aria-invalid:border-destructive md:text-ui",
                    BLOCKED_FIELD,
                  )}
                />
                <p id={id("counter")} className="text-xs text-muted-foreground tabular-nums">
                  {Array.from(body.trim()).length} / {REVIEW_BODY_LIMIT} znaków
                </p>
                {errors.body && (
                  <p id={id("body-error")} className="text-sm text-destructive">
                    {errors.body}
                  </p>
                )}
              </div>
              <p className="text-sm text-soft-foreground">Opinię publikujemy po moderacji, także po każdej zmianie.</p>
              <Button type="submit" className="self-start" aria-disabled={busy || undefined}>
                {phase.review === null ? "Wystaw opinię" : "Zapisz zmiany"}
              </Button>
            </form>
          ) : (
            <p className="text-soft-foreground">Opinię wystawia klient, który kupił ten produkt i go otrzymał.</p>
          )}
        </>
      )}
    </section>
  );
}
