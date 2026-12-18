export const customerPhoneHint = "Indonesia: 08… · Luar Indonesia: +kode negara…";
export const customerPhoneError = "Nomor Indonesia harus diawali 08. Nomor luar Indonesia harus diawali + dan kode negara, contoh +6581234567.";

export function normalizeCustomerPhone(value) {
  return value.replace(/[\s().-]/gu, "").replace(/^\+?628/, "08");
}

export function customerPhoneValid(value) {
  if (value.length > 40) return false;
  const phone = normalizeCustomerPhone(value);
  if (!phone) return value.trim() === "";
  const key = phone.startsWith("0") ? `62${phone.slice(1)}` : phone.slice(1);
  return /^(?:08[0-9]+|\+(?!62)[1-9][0-9]+)$/.test(phone) && key.length >= 5 && key.length <= 15;
}
