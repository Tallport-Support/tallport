// One local, pinned language model per helper. Only stdin and stdout carry post text.
// With "html" after the model's config, each text is HTML: its markup is kept, and the content of
// code, kbd and the like is left as it is.
#include <cstdint>
#include <iostream>
#include <string>
#include "translator/service.h"

int main(int argc, char **argv) {
  using namespace marian::bergamot;
  if (argc != 2 && !(argc == 3 && std::string(argv[2]) == "html")) return 1;
  ResponseOptions options;
  options.HTML = argc == 3;
  // Where the markup goes in the translation: by the words each was beside (the model's alignment: soft).
  options.alignment = options.HTML;
  BlockingService service(BlockingService::Config{});
  auto model = std::make_shared<TranslationModel>(parseOptionsFromFilePath(argv[1]));
  uint32_t length;
  while (std::cin.read(reinterpret_cast<char *>(&length), sizeof(length))) {
    if (!length || length > 65536) return 2;
    std::string input(length, '\0');
    if (!std::cin.read(input.data(), length)) return 3;
    auto responses = service.translateMultiple(model, {std::move(input)}, {options});
    const auto &text = responses.at(0).target.text;
    length = text.size();
    std::cout.write(reinterpret_cast<char *>(&length), sizeof(length));
    std::cout.write(text.data(), length).flush();
  }
}
