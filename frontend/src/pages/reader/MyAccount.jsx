import { useState } from "react";
import { changePasswordApi, updateProfileApi } from "../../api/auth";
import { useAuth } from "../../context/AuthContext";
import { useDialog } from "../../context/DialogContext";
import PasswordInput from "../../components/PasswordInput";

export default function MyAccount() {
  const { notify } = useDialog();
  const { user, refreshUser } = useAuth();
  const [profileForm, setProfileForm] = useState({
    name: user?.name || "",
    phone: user?.phone || "",
    address: user?.address || "",
  });
  const [passwordForm, setPasswordForm] = useState({
    current_password: "",
    new_password: "",
    new_password_confirmation: "",
  });

  const submitProfile = async (e) => {
    e.preventDefault();
    try {
      await updateProfileApi(profileForm);
      await refreshUser();
      notify("Cập nhật thông tin thành công.", "success");
    } catch (e2) {
      notify(Object.values(e2.response?.data?.errors || {})[0]?.[0] || e2.response?.data?.message || "Không thể cập nhật thông tin.", "error");
    }
  };

  const submitPassword = async (e) => {
    e.preventDefault();
    try {
      await changePasswordApi(passwordForm);
      notify("Đổi mật khẩu thành công.", "success");
      setPasswordForm({ current_password: "", new_password: "", new_password_confirmation: "" });
    } catch (e2) {
      notify(Object.values(e2.response?.data?.errors || {})[0]?.[0] || e2.response?.data?.message || "Không thể đổi mật khẩu.", "error");
    }
  };

  return (
    <div className="mx-auto max-w-2xl space-y-8">
      <h1 className="text-xl font-bold text-gray-900">Tài khoản của tôi</h1>

      <form onSubmit={submitProfile} className="card space-y-4 p-6">
        <h2 className="font-semibold text-gray-800">Thông tin cá nhân</h2>

        <div>
          <label className="label">Họ và tên <span className="text-rose-500">*</span></label>
          <input
            className="input"
            required
            value={profileForm.name}
            onChange={(e) => setProfileForm({ ...profileForm, name: e.target.value })}
          />
        </div>
        <div>
          <label className="label">Email</label>
          <input className="input bg-gray-100" value={user?.email} disabled />
        </div>
        <div>
          <label className="label">Số điện thoại</label>
          <input
            className="input"
            value={profileForm.phone || ""}
            onChange={(e) => setProfileForm({ ...profileForm, phone: e.target.value })}
          />
        </div>
        <div>
          <label className="label">Địa chỉ</label>
          <input
            className="input"
            value={profileForm.address || ""}
            onChange={(e) => setProfileForm({ ...profileForm, address: e.target.value })}
          />
        </div>
        <button type="submit" className="btn-primary">
          Lưu thay đổi
        </button>
      </form>

      <form onSubmit={submitPassword} className="card space-y-4 p-6">
        <h2 className="font-semibold text-gray-800">Đổi mật khẩu</h2>

        <div>
          <label className="label">Mật khẩu hiện tại <span className="text-rose-500">*</span></label>
          <PasswordInput
            className="input"
            required
            value={passwordForm.current_password}
            onChange={(e) => setPasswordForm({ ...passwordForm, current_password: e.target.value })}
          />
        </div>
        <div>
          <label className="label">Mật khẩu mới <span className="text-rose-500">*</span></label>
          <PasswordInput
            className="input"
            required
            minLength={6}
            value={passwordForm.new_password}
            onChange={(e) => setPasswordForm({ ...passwordForm, new_password: e.target.value })}
          />
        </div>
        <div>
          <label className="label">Nhập lại mật khẩu mới <span className="text-rose-500">*</span></label>
          <PasswordInput
            className="input"
            required
            value={passwordForm.new_password_confirmation}
            onChange={(e) => setPasswordForm({ ...passwordForm, new_password_confirmation: e.target.value })}
          />
        </div>
        <button type="submit" className="btn-primary">
          Đổi mật khẩu
        </button>
      </form>
    </div>
  );
}
