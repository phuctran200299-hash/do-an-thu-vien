import apiClient from "./client";

export const uploadImageApi = (file) => {
  const data = new FormData();
  data.append("image", file);
  return apiClient.post("/uploads/image", data);
};
