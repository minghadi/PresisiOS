export const dynamic = "force-dynamic";
export const runtime = "nodejs";

async function forward(request, context) {
  const { path } = await context.params;
  const api = process.env.KAMALAYA_API_URL || "http://127.0.0.1:4182";
  const query = new URL(request.url).search;
  const headers = new Headers();
  for (const name of ["content-type", "cookie", "x-csrf-token", "origin"]) {
    if (request.headers.has(name)) headers.set(name, request.headers.get(name));
  }
  try {
    const response = await fetch(
      `${api}/api/${path.map(encodeURIComponent).join("/")}${query}`,
      {
        method: request.method,
        headers,
        body: request.method === "GET" ? undefined : await request.text(),
        cache: "no-store",
        redirect: "error",
        signal: AbortSignal.timeout(75000),
      },
    );
    const outgoing = new Headers();
    for (const name of [
      "content-type",
      "content-disposition",
      "cache-control",
      "x-content-type-options",
      "content-security-policy",
    ]) {
      if (response.headers.has(name))
        outgoing.set(name, response.headers.get(name));
    }
    for (const cookie of response.headers.getSetCookie())
      outgoing.append("set-cookie", cookie);
    return new Response(await response.arrayBuffer(), {
      status: response.status,
      headers: outgoing,
    });
  } catch {
    return Response.json(
      { error: "Server Symfony belum tersedia. Periksa layanan backend." },
      { status: 502 },
    );
  }
}

export const GET = forward;
export const POST = forward;
