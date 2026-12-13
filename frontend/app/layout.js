import "./globals.css";

export const metadata = {
  title: "Kamalaya — Operations",
  description: "Ruang kerja operasional Kamalaya Family Reflexology",
};

export default function RootLayout({ children }) {
  return (
    <html lang="id">
      <body>{children}</body>
    </html>
  );
}
