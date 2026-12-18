import { useQuery } from "@tanstack/react-query";
import { fetchBlogPosts } from "@/lib/admin-api";

/** The Blog link is only shown once at least one article is published (QA B-47 / LP-10). */
export function useHasBlogPosts(): boolean {
  const { data } = useQuery({
    queryKey: ["blog", "exists"],
    queryFn: () => fetchBlogPosts(),
    staleTime: 5 * 60_000,
    retry: false,
  });
  return (data?.length ?? 0) > 0;
}
