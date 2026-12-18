import { createFileRoute } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import { Card } from "@/components/ui/card";
import { ImageWithFallback } from "@/components/brand/ImageWithFallback";

export const Route = createFileRoute("/app-icons")({
  head: () => ({
    meta: [
      { title: "App Icons — Talimi" },
      { name: "description", content: "Talimi logo and app icon brand assets." },
      { property: "og:title", content: "App Icons — Talimi" },
      { property: "og:description", content: "Talimi logo and app icon brand assets." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary_large_image" },
    ],
  }),
  component: AppIconsPage,
});

const icons = [
  {
    src: "/brand/talimi-logo.png",
    title: "Full Logo",
    desc: "The supplied Talimi logo (icon and wordmark).",
  },
  {
    src: "/brand/talimi-icon.png",
    title: "Icon",
    desc: "The standalone Talimi icon on a transparent background.",
  },
  {
    src: "/brand/app-icon-1024.png",
    title: "App Icon",
    desc: "The icon centred on a white square with safe margins, for app stores and home screens.",
  },
  {
    src: "/brand/favicon.png",
    title: "Favicon",
    desc: "Browser tab and bookmark icon (also available as favicon.ico).",
  },
];

function AppIconsPage() {
  return (
    <MarketingShell>
      <PageHeader
        eyebrow="Brand"
        title="Talimi Logo & App Icons"
        subtitle='The official Talimi brand mark and app icons. The logo uses the "Poppins" font.'
      />
      <section className="py-16">
        <div className="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
          <div className="grid gap-8 sm:grid-cols-2 lg:grid-cols-3">
            {icons.map((icon) => {
              const isFullLogo = icon.title === "Full Logo";
              return (
                <Card
                  key={icon.title}
                  className="border-border/70 p-6 text-center shadow-soft transition-all hover:-translate-y-1 hover:shadow-card"
                >
                  <a
                    href={icon.src}
                    target="_blank"
                    rel="noreferrer"
                    className="focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring inline-block"
                  >
                    {isFullLogo ? (
                      <ImageWithFallback
                        src={icon.src}
                        alt={icon.title}
                        width={480}
                        height={160}
                        className="mx-auto max-h-64 w-full max-w-md object-contain"
                      />
                    ) : (
                      <ImageWithFallback
                        src={icon.src}
                        alt={icon.title}
                        width={180}
                        height={180}
                        className="mx-auto h-40 w-40 rounded-[2.5rem] object-contain shadow-card"
                      />
                    )}
                  </a>
                  <h3 className="mt-5 text-lg font-semibold">{icon.title}</h3>
                  <p className="mt-2 text-sm text-muted-foreground">{icon.desc}</p>
                </Card>
              );
            })}
          </div>
        </div>
      </section>
    </MarketingShell>
  );
}
