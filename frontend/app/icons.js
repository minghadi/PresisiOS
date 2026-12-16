const paths = {
  message: "M21 11a9 9 0 0 1-9 9c-2 0-3-1-4-1l-6 2 2-6c-1-1-1-2-1-4a9 9 0 1 1 18 0 M8 8h8 M8 12h6",
  box: "M3 7l9-4 9 4-9 4z M3 7v10l9 4 9-4V7 M12 11v10 M7 5l9 4",
  grid: "M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z",
  activity: "M3 12h4l3-8 4 16 3-8h4",
  wallet: "M3 6h17v14H3z M3 6V3h14v3 M16 11h5v5h-5z",
  calendar: "M4 5h16v16H4z M8 3v4 M16 3v4 M4 10h16",
  users:
    "M16 21v-3c0-3-3-4-6-4s-6 1-6 4v3 M6 6a4 4 0 1 0 8 0a4 4 0 1 0-8 0 M18 3a4 4 0 0 1 0 8 M19 15c2 1 2 3 2 6",
  room: "M4 21V3h16v18 M2 21h20 M14 12h1",
  check: "M5 12l4 4L19 6",
  plus: "M12 5v14 M5 12h14",
  arrow: "M5 12h14 M14 7l5 5-5 5",
  logout: "M9 4H4v16h5 M9 12h12 M17 8l4 4-4 4",
  settings:
    "M12 8a4 4 0 1 0 0 8a4 4 0 1 0 0-8 M12 2v3 M12 19v3 M2 12h3 M19 12h3 M5 5l2 2 M17 17l2 2 M19 5l-2 2 M7 17l-2 2",
  list: "M9 5h12 M9 12h12 M9 19h12 M3 5h1 M3 12h1 M3 19h1",
  chart: "M4 3v18h17 M8 16v-5 M13 16V6 M18 16V9",
  shield: "M12 3l8 3v6c0 5-8 9-8 9s-8-4-8-9V6z M8 12l3 3 5-6",
  menu: "M4 6h16 M4 12h16 M4 18h16",
  close: "M5 5l14 14 M19 5L5 19",
  search: "M10 3a7 7 0 1 0 0 14a7 7 0 1 0 0-14 M15 15l6 6",
  history: "M3 11a9 9 0 1 1 2 7 M3 4v7h7 M12 7v5l3 2",
  gift: "M3 8h18v4H3z M5 12v9h14v-9 M12 8v13 M12 8H8a3 3 0 1 1 3-3z M12 8h4a3 3 0 1 0-3-3z",
};
export function Icon({ name }) {
  return (
    <svg className="icon" viewBox="0 0 24 24" aria-hidden="true">
      <path d={paths[name] || paths.grid} />
    </svg>
  );
}
