# The native app's fuzzer (fuzz/site.c; docs/testing.md). Everything else here
# is npm's and composer's: see CLAUDE.md. Box's lab/lab fuzzes any project that
# builds this target:
#
#   make FUZZ=1 build/O2-fuzz/bin/fuzz-site
#   build/O2-fuzz/bin/fuzz-site CORPUS-DIR fuzz/seeds/site
#
# CSERVE_DIR: another c-serve than the submodule.
CSERVE_DIR ?= c-serve

build/O2-fuzz/bin/fuzz-%: FORCE
	$(MAKE) --no-print-directory -C $(CSERVE_DIR) -f Makefile -f $(CURDIR)/fuzz/fuzz.mk \
		FUZZ=1 APP_DIR=$(CURDIR) EXTERNAL_APPS=neurosys=$(CURDIR)/app build/O2-fuzz/bin/app-fuzz-$*
	@mkdir -p $(@D)
	cp $(CSERVE_DIR)/build/O2-fuzz/bin/app-fuzz-$* $@

FORCE:
.PHONY: FORCE
