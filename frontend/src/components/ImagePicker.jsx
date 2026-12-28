import { useRef, useState } from "react";
import { ImagePlus, Loader2 } from "lucide-react";
import { uploadImageApi } from "../api/uploads";

const MAX_SIZE = 2 * 1024 * 1024;

/** Bấm vào khung ảnh để chọn tệp từ máy; ảnh được tải lên ngay và trả về đường dẫn qua onChange. */
export default function ImagePicker({ value, onChange, onBusyChange, className = "h-40 w-28 rounded-xl" }) {
  const inputRef = useRef(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  const setUploading = (v) => {
    setBusy(v);
    onBusyChange?.(v);
  };

  const pick = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = ""; // chọn lại đúng tệp vừa rồi vẫn nhận
    if (!file) return;
    setError(null);
    if (file.size > MAX_SIZE) return setError("Ảnh tối đa 2MB.");
    setUploading(true);
    try {
      const res = await uploadImageApi(file);
      onChange(res.data.url);
    } catch (e2) {
      setError(e2.response?.data?.message || "Không tải được ảnh lên.");
    } finally {
      setUploading(false);
    }
  };

  return (
    <div className="flex shrink-0 flex-col items-center gap-1.5">
      <button
        type="button"
        onClick={() => inputRef.current.click()}
        disabled={busy}
        aria-label={value ? "Đổi ảnh" : "Chọn ảnh"}
        className={`group relative flex items-center justify-center overflow-hidden border-2 border-dashed border-gray-300 bg-gray-50 text-gray-400 transition hover:border-primary-400 hover:text-primary-600 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200 ${className}`}
      >
        {value ? (
          <>
            <img src={value} alt="" className="h-full w-full object-cover" />
            <span className="absolute inset-0 flex items-center justify-center bg-gray-900/50 text-xs font-semibold text-white opacity-0 transition group-hover:opacity-100">
              Đổi ảnh
            </span>
          </>
        ) : (
          <span className="flex flex-col items-center gap-1 text-xs font-semibold">
            <ImagePlus size={22} />
            Chọn ảnh
          </span>
        )}
        {busy && (
          <span className="absolute inset-0 flex items-center justify-center bg-white/80">
            <Loader2 size={22} className="animate-spin text-primary-600" />
          </span>
        )}
      </button>
      <input ref={inputRef} type="file" accept="image/jpeg,image/png,image/webp" className="hidden" onChange={pick} />
      {value && !busy && (
        <button type="button" onClick={() => onChange("")} className="text-xs text-gray-400 hover:text-rose-600">
          Xoá ảnh
        </button>
      )}
      {error && <p className="max-w-[8rem] text-center text-xs text-rose-600">{error}</p>}
    </div>
  );
}
