export default defineNuxtPlugin(() => ({
  provide: {
    t: useInterfaceLanguage().t,
  },
}))
