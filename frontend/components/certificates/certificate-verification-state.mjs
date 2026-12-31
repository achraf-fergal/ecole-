export function createInitialCertificateVerificationState() {
  return {
    token: null,
    loading: true,
    data: null,
    error: "",
  };
}

export function certificateVerificationReducer(state, action) {
  if (action.type === "start") {
    return {
      token: action.token,
      loading: true,
      data: null,
      error: "",
    };
  }

  if (action.token !== state.token) {
    return state;
  }

  if (action.type === "success") {
    return {
      ...state,
      loading: false,
      data: action.data,
      error: "",
    };
  }

  if (action.type === "error") {
    return {
      ...state,
      loading: false,
      data: null,
      error: action.error,
    };
  }

  return state;
}
