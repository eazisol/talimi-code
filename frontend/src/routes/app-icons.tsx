import { createFileRoute } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import { Card } from "@/components/ui/card";
import { ImageWithFallback } from "@/components/brand/ImageWithFallback";

import logoFull from "@/assets/talimi-logo-full.png.asset.json";
import iconSilver from "@/assets/talimi-icon-silver.png.asset.json";
import iconWhiteFlat from "@/assets/talimi-icon-white-flat.png.asset.json";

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
    src: logoFull.url,
    title: "Full Logo",
    desc: 'Talimi wordmark with tagline. The logo typeface is "Poppins".',
    wide: true,
  },
  {
    src: iconSilver.url,
    title: "App Icon — Silver",
    desc: "Metallic silver mark on the signature purple.",
  },
  {
    src: iconWhiteFlat.url,
    title: "App Icon — White",
    desc: "Flat white mark on the signature purple.",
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
