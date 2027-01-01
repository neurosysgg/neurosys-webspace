# Read by c-serve's make after its own Makefile, from its directory (../Makefile):
# a fuzzer of the app's, with the app and c-serve linked in. The password check
# is wrapped: fuzz/site.c says why.
$(BIN)/app-fuzz-%: $(APP_DIR)/fuzz/%.c $(call obj,$(SRC)) $(call app_obj,neurosys)
	@mkdir -p $(@D)
	$(CC) $(CFLAGS) -Ifuzz -fsanitize=fuzzer,address,undefined \
		-Wl,--wrap=cserve_password_matches $^ $(LDLIBS) -o $@
