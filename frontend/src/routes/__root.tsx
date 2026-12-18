import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import {
  Outlet,
  Link,
  createRootRouteWithContext,
  useRouter,
  HeadContent,
  Scripts,
  type ErrorComponentProps,
} from "@tanstack/react-router";
import type { ReactNode } from "react";

import appCss from "../styles.css?url";
import { I18nProvider, useI18n } from "@/lib/i18n";
import { DirectionProvider } from "@radix-ui/react-direction";
import { currentLang } from "@/lib/i18n-lang";
import { appText, useAppT } from "@/lib/i18n-app";
import { Toaster } from "@/components/ui/sonner";
import { AuthProvider } from "@/lib/auth";
import { NotificationsProvider } from "@/lib/notifications-store";
import { MobileAppControls } from "@/components/app/MobileAppControls";
import { LocaleSync } from "@/components/app/LocaleSync";
import { RoleGate } from "@/components/app/RoleGate";

// Social preview image: Talimi's own brand file, served from this site. VITE_SITE_URL (optional, no trailing slash) makes the URL
// absolute, which crawlers need; nothing is hard-coded here and no third-party host is involved.
const SITE_ORIGIN = ((import.meta.env.VITE_SITE_URL as string | undefined) ?? "").trim().replace(/\/+$/, "");
const SOCIAL_IMAGE = `${SITE_ORIGIN}/brand/talimi-logo.png`;

function NotFoundComponent() {
  const { t } = useAppT();
  return (
    <div className="flex min-h-screen items-center justify-center bg-background px-4">
      <div className="max-w-md text-center">
        <h1 className="text-7xl font-bold text-foreground">404</h1>
        <h2 className="mt-4 text-xl font-semibold text-foreground">{t.errorPages.notFoundTitle}</h2>
        <p className="mt-2 text-sm text-muted-foreground">{t.errorPages.notFoundBody}</p>
        <div className="mt-6">
          <Link
            to="/"
            className="inline-flex items-center justify-center rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground transition-colors hover:bg-primary/90"
          >
            {t.errorPages.goHome}
          </Link>
        </div>
      </div>
    </div>
  );
}

function ErrorComponent({ error, reset }: ErrorComponentProps) {
  console.error(error);
  const router = useRouter();
  // Rendered in place of the whole app, so the language provider may be missing.
  const t = appText(currentLang());
  return (
    <div className="flex min-h-screen items-center justify-center bg-background px-4">
      <div className="max-w-md text-center">
        <h1 className="text-xl font-semibold tracking-tight text-foreground">
          {t.errorPages.loadFailedTitle}
        </h1>
        <p className="mt-2 text-sm text-muted-foreground">{t.errorPages.loadFailedBody}</p>
        <div className="mt-6 flex flex-wrap justify-center gap-2">
          <button
            onClick={() => {
              router.invalidate();
              reset();
            }}
            className="inline-flex items-center justify-center rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground transition-colors hover:bg-primary/90"
          >
            {t.errorPages.tryAgain}
          </button>
          <a
            href="/"
            className="inline-flex items-center justify-center rounded-md border border-input bg-background px-4 py-2 text-sm font-medium text-foreground transition-colors hover:bg-accent"
          >
            {t.errorPages.goHome}
          </a>
        </div>
      </div>
    </div>
  );
}

export const Route = createRootRouteWithContext<{ queryClient: QueryClient }>()({
  head: () => ({
    meta: [
      { charSet: "utf-8" },
      { name: "viewport", content: "width=device-width, initial-scale=1" },
      { title: "Talimi — AI Lecture Summaries & Study Tools for Students" },
      {
        name: "description",
        content:
          "Talimi helps students record and upload lectures, get instant AI summaries, generate flashcards and quizzes, and study smarter. Summarize. Study. Communicate.",
      },
      { name: "author", content: "Talimi" },
      { property: "og:title", content: "Talimi — AI Lecture Summaries & Study Tools for Students" },
      {
        property: "og:description",
        content:
          "Talimi helps students record and upload lectures, get instant AI summaries, generate flashcards and quizzes, and study smarter. Summarize. Study. Communicate.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary_large_image" },
      {
        name: "twitter:title",
        content: "Talimi — AI Lecture Summaries & Study Tools for Students",
      },
      {
        name: "twitter:description",
        content:
          "Talimi helps students record and upload lectures, get instant AI summaries, generate flashcards and quizzes, and study smarter. Summarize. Study. Communicate.",
      },
      { property: "og:image", content: SOCIAL_IMAGE },
      { name: "twitter:image", content: SOCIAL_IMAGE },
    ],
    links: [
      { rel: "stylesheet", href: appCss },
      { rel: "icon", type: "image/png", href: "/favicon.png" },
      { rel: "icon", href: "/favicon.ico", sizes: "any" },
      { rel: "apple-touch-icon", href: "/brand/apple-touch-icon.png" },
      { rel: "manifest", href: "/site.webmanifest" },
      { rel: "preconnect", href: "https://fonts.googleapis.com" },
      { rel: "preconnect", href: "https://fonts.gstatic.com", crossOrigin: "anonymous" },
      {
        rel: "stylesheet",
        href: "https://fonts.googleapis.com/css2?family=Sora:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Noto+Sans+Arabic:wght@400;500;600;700;800&family=Noto+Sans+Hebrew:wght@400;500;600;700;800&display=swap",
      },
    ],
  }),
  shellComponent: RootShell,
  component: RootComponent,
  notFoundComponent: NotFoundComponent,
  errorComponent: ErrorComponent,
});

function RootShell({ children }: { children: ReactNode }) {
  return (
    <html lang="en">
      <head>
        <HeadContent />
      </head>
      <body>
        {children}
        <Scripts />
      </body>
    </html>
  );
}

/**
 * Client feedback L-1/L-2/L-5/G-1: Radix parts (Tabs, Select, DropdownMenu, Switch ...) default to LTR unless a
 * DirectionProvider says otherwise, so in Hebrew/Arabic they rendered mirrored. One provider at the root fixes them all.
 */
function RadixDirection({ children }: { children: React.ReactNode }) {
  const { dir } = useI18n();
  return <DirectionProvider dir={dir}>{children}</DirectionProvider>;
}

function RootComponent() {
  const { queryClient } = Route.useRouteContext();

  return (
    <QueryClientProvider client={queryClient}>
      <AuthProvider>
        <NotificationsProvider>
          <I18nProvider>
            <RadixDirection>
            <LocaleSync />
            <MobileAppControls />
            {/* Required: nested routes render here. Removing <Outlet /> breaks all child routes. */}
            <RoleGate>
              <Outlet />
            </RoleGate>
            <Toaster />
            </RadixDirection>
          </I18nProvider>
        </NotificationsProvider>
      </AuthProvider>
    </QueryClientProvider>
  );
}
