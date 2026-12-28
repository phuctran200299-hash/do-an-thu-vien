// Một cách gọi tên tình trạng sách dùng chung cho thẻ sách, trang chủ, trợ lý AI và trang chi tiết.
// borrowable_quantity đã trừ số bản đang giữ cho người đặt trước.
export function stockStatus(book) {
  const borrowable = book.borrowable_quantity ?? book.available_quantity;
  if (borrowable > 0) return { key: "in", label: "Còn sách", count: borrowable };
  if (book.available_quantity > 0) return { key: "held", label: "Đang giữ chỗ", count: 0 };
  return { key: "out", label: "Hết sách", count: 0 };
}
